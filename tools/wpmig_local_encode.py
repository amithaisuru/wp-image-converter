#!/usr/bin/env python3
"""
Encode WebP files on this computer for the WebP Migrator plugin.

Use it when the web server cannot encode reliably (small temp disk, low memory),
which shows up as WebP images whose lower part is grey noise or stripes.

What it does, for every JPEG/PNG/GIF attachment still to convert:
  1. downloads each original file (main image, -scaled original, every sub-size,
     edited-image backups) through the plugin's REST API,
  2. encodes it to WebP with Pillow, using the quality/lossless settings of the site,
  3. decodes the WebP again and compares it with the original (same check as the
     plugin), so a damaged file is never uploaded,
  4. uploads the WebP. The server stores it, bound to the exact original it came from.

Nothing on the site changes yet. Afterwards start the migration as usual
(wp-admin > WebP Migrator, or "wp webp-migrator start"). The run uses the
uploaded files instead of encoding on the server, and does everything else as
before: in-place conversion, reference replacement, cache clearing, verify,
trash and rollback. If an original changed after its WebP was uploaded, the
uploaded file is ignored.

Requirements: Python 3.8+, Pillow with WebP support (pip install pillow), and an
Application Password for an administrator (wp-admin > Users > Profile >
Application Passwords). The site must use HTTPS for Application Passwords.

Examples:
  python wpmig_local_encode.py --site https://example.com --user admin
  python wpmig_local_encode.py --site https://example.com --user admin --only 120,121 --save ./webp-preview
  python wpmig_local_encode.py --site https://example.com --user admin --dry-run
  python wpmig_local_encode.py --site https://example.com --user admin --clear

The password is read from the WPMIG_APP_PASSWORD environment variable, or asked for.
"""

from __future__ import annotations

import argparse
import base64
import concurrent.futures
import getpass
import hashlib
import http.client
import io
import json
import os
import shutil
import ssl
import stat
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

try:
    from PIL import Image, features
except ImportError:  # pragma: no cover
    sys.exit("Pillow is required: pip install pillow")

VERSION = "1.0"

# Same limits as the plugin (Image_Inspector::WEBP_MAX, Pixel_Check).
WEBP_MAX = 16383
CHECK_SIZE = 64
MAX_ROW_ERROR = 0.15
MAX_MEAN_ERROR = 0.06

# Imagick option webp:method=4 in the plugin.
WEBP_METHOD = 4

Image.MAX_IMAGE_PIXELS = None  # The site's megapixel limit is applied instead.


class Skip(Exception):
    """The file is not converted (the server would skip it too)."""


class Failure(Exception):
    """The file could not be processed."""


# --------------------------------------------------------------------------- HTTP


# Errors that mean a kept-alive connection was closed by the server while idle.
# The request did not get a response, so it is sent again on a new connection.
STALE_CONNECTION = (
    http.client.RemoteDisconnected,
    http.client.CannotSendRequest,
    http.client.ResponseNotReady,
    ConnectionResetError,
    ConnectionAbortedError,
    BrokenPipeError,
    ssl.SSLEOFError,
    ssl.SSLZeroReturnError,
)

REDIRECTS = (301, 302, 303, 307, 308)


class Site:
    """
    Small REST client. Uses ?rest_route= so it works without pretty permalinks.

    Each worker thread keeps its own open connection to the site (HTTP keep-alive),
    so the TCP and TLS handshakes happen once per worker instead of once per request.
    Every request this script makes can safely be sent twice (downloads, and uploads
    that replace the stored file), so a request that fails because the server closed
    an idle connection is resent once on a fresh connection.
    """

    MAX_REDIRECTS = 5

    def __init__(self, base: str, user: str, password: str, insecure: bool, timeout: int, keepalive: bool = True):
        self.base = base.rstrip("/")
        token = base64.b64encode(f"{user}:{password.replace(' ', '')}".encode()).decode()
        self.headers = {
            "Authorization": "Basic " + token,
            "User-Agent": f"wpmig-local-encoder/{VERSION}",
        }
        self.timeout = timeout
        self.ctx = ssl._create_unverified_context() if insecure else ssl.create_default_context()  # noqa: S323
        # http.client ignores proxy settings; with a proxy configured, urllib is used instead.
        self.keepalive = keepalive and not urllib.request.getproxies()
        self.local = threading.local()
        self.lock = threading.Lock()
        self.connections: list = []
        self.requests = self.opened = self.reconnects = 0

    def url(self, route: str, params: dict | None = None) -> str:
        query = {"rest_route": route}
        query.update(params or {})
        return self.base + "/?" + urllib.parse.urlencode(query, safe="/")

    def call(self, method: str, route: str, params: dict | None = None, body: bytes | None = None,
             content_type: str | None = None, attempts: int = 4):
        """Returns (status, headers, bytes). Retries on network errors, 429 and 5xx."""
        headers = dict(self.headers)
        if content_type:
            headers["Content-Type"] = content_type
        url = self.url(route, params)
        delay = 2.0
        for attempt in range(1, attempts + 1):
            try:
                status, resp_headers, data = self._follow(method, url, headers, body)
            except (OSError, http.client.HTTPException) as err:
                if attempt < attempts:
                    time.sleep(delay)
                    delay *= 2
                    continue
                raise Failure(f"network error: {getattr(err, 'reason', None) or err!r}") from err
            if attempt < attempts and (status == 429 or status >= 500):
                time.sleep(delay)
                delay *= 2
                continue
            return status, resp_headers, data
        raise Failure("request failed")  # pragma: no cover

    def close(self) -> None:
        """Closes every connection (call once the workers have finished)."""
        with self.lock:
            for conn in self.connections:
                conn.close()
            self.connections.clear()

    # -- one request, following redirects inside the same site ---------------------

    def _follow(self, method: str, url: str, headers: dict, body: bytes | None):
        if not self.keepalive:
            return self._urllib(method, url, headers, body)
        for _ in range(self.MAX_REDIRECTS + 1):
            status, resp_headers, data = self._exchange(method, url, headers, body)
            location = resp_headers.get("Location")
            if status not in REDIRECTS or not location:
                return status, resp_headers, data
            new = urllib.parse.urljoin(url, location)
            old_p, new_p = urllib.parse.urlsplit(url), urllib.parse.urlsplit(new)
            # Credentials are only sent to the same host, and never downgraded to plain HTTP.
            if new_p.hostname != old_p.hostname or (old_p.scheme == "https" and new_p.scheme != "https"):
                raise Failure(f"the site redirects to {new_p.scheme}://{new_p.netloc}/; use that address with --site")
            url = new
        raise Failure("too many redirects")

    def _exchange(self, method: str, url: str, headers: dict, body: bytes | None):
        """One request on this thread's kept-alive connection."""
        parts = urllib.parse.urlsplit(url)
        key = (parts.scheme, parts.netloc)
        target = (parts.path or "/") + ("?" + parts.query if parts.query else "")
        conn, reused = self._connection(key)
        with self.lock:
            self.requests += 1
        try:
            resp, data = self._send(conn, method, target, headers, body)
        except STALE_CONNECTION:
            self._drop(key)
            if not reused:
                raise
            with self.lock:
                self.reconnects += 1
            conn, _ = self._connection(key)
            try:
                resp, data = self._send(conn, method, target, headers, body)
            except BaseException:
                self._drop(key)
                raise
        except BaseException:
            # Timeout, partial response, TLS error...: the connection state is unknown.
            self._drop(key)
            raise
        if resp.will_close:
            self._drop(key)
        return resp.status, resp.headers, data

    @staticmethod
    def _send(conn, method: str, target: str, headers: dict, body: bytes | None):
        conn.request(method, target, body=body, headers=headers)
        resp = conn.getresponse()
        data = resp.read()  # Always read the whole body, so the connection can be reused.
        return resp, data

    def _connection(self, key: tuple):
        """(connection, reused) for this thread."""
        pool = self.local.__dict__.setdefault("pool", {})
        conn = pool.get(key)
        if conn is not None:
            return conn, True
        scheme, netloc = key
        if scheme == "https":
            conn = http.client.HTTPSConnection(netloc, timeout=self.timeout, context=self.ctx)
        else:
            conn = http.client.HTTPConnection(netloc, timeout=self.timeout)
        pool[key] = conn
        with self.lock:
            self.opened += 1
            self.connections.append(conn)
        return conn, False

    def _drop(self, key: tuple) -> None:
        conn = self.local.__dict__.setdefault("pool", {}).pop(key, None)
        if conn is not None:
            conn.close()
            with self.lock:
                if conn in self.connections:
                    self.connections.remove(conn)

    def _urllib(self, method: str, url: str, headers: dict, body: bytes | None):
        """Without keep-alive: a new connection per request (follows redirects itself)."""
        with self.lock:
            self.requests += 1
            self.opened += 1
        req = urllib.request.Request(url, data=body, method=method, headers=headers)
        try:
            with urllib.request.urlopen(req, timeout=self.timeout, context=self.ctx) as resp:
                return resp.status, resp.headers, resp.read()
        except urllib.error.HTTPError as err:
            return err.code, err.headers, err.read()

    def json(self, method: str, route: str, params: dict | None = None):
        status, _, data = self.call(method, route, params)
        payload = parse_json(data)
        if status >= 400:
            raise Failure(error_text(status, payload, data))
        return payload


def parse_json(data: bytes):
    try:
        return json.loads(data.decode("utf-8"))
    except (ValueError, UnicodeDecodeError):
        return None


def error_text(status: int, payload, raw: bytes) -> str:
    if isinstance(payload, dict) and payload.get("message"):
        return f"HTTP {status}: {payload['message']} ({payload.get('code', '')})"
    snippet = raw[:200].decode("utf-8", "replace").strip().replace("\n", " ")
    return f"HTTP {status}: {snippet or 'no response body'}"


# ----------------------------------------------------------------------- Encoding


def icc_space(profile: bytes | None) -> str:
    """Colour space of an ICC profile ('RGB ', 'GRAY', 'CMYK', ...)."""
    if not profile or len(profile) < 20:
        return ""
    return profile[16:20].decode("ascii", "replace")


def to_8bit(im: Image.Image) -> Image.Image:
    """16-bit / 32-bit greyscale PNG to 8-bit 'L'."""
    return im.convert("I").point(lambda v: v / 256).convert("L")


def prepare(im: Image.Image) -> tuple[Image.Image, bytes | None]:
    """Converts to RGB/RGBA like the plugin does (CMYK becomes sRGB) and picks the ICC profile to keep."""
    icc = im.info.get("icc_profile")
    mode = im.mode
    if mode == "CMYK":
        # Imagick: transformImageColorspace(sRGB) and the CMYK profile is removed.
        return im.convert("RGB"), None
    if mode in ("I;16", "I;16B", "I;16L", "I"):
        im = to_8bit(im)
        mode = im.mode
    has_alpha = mode in ("RGBA", "LA", "PA") or (mode in ("P", "L", "RGB") and "transparency" in im.info)
    im = im.convert("RGBA" if has_alpha else "RGB")
    # Keep only an RGB profile; a grey profile does not describe RGB pixels.
    return im, icc if icc_space(icc) == "RGB " else None


def encode(src: bytes, settings: dict) -> tuple[bytes, Image.Image, tuple[int, int]]:
    """Returns (webp bytes, prepared source image, (width, height))."""
    try:
        im = Image.open(io.BytesIO(src))
        fmt = im.format
        if fmt not in ("JPEG", "PNG", "GIF"):
            raise Skip(f"content is {fmt or 'not an image'}")
        width, height = im.size
        if width > WEBP_MAX or height > WEBP_MAX:
            raise Skip("too large for WebP")
        if width * height > int(settings["max_megapixels"]) * 1_000_000:
            raise Skip(f"above the {settings['max_megapixels']} MP limit")
        if fmt == "GIF" and getattr(im, "n_frames", 1) > 1:
            raise Skip("animated GIF")
        im.load()
    except Skip:
        raise
    except Exception as err:  # Truncated or corrupt original.
        raise Failure(f"cannot decode the original: {err}") from err

    exif = im.info.get("exif")
    xmp = im.info.get("xmp") or im.info.get("XML:com.adobe.xmp")
    prepared, icc = prepare(im)

    opts = {"method": WEBP_METHOD}
    if settings.get("lossless") and fmt != "JPEG":
        opts.update(lossless=True, quality=100)
    else:
        opts.update(lossless=False, quality=int(settings["quality"]), alpha_quality=100)
    if icc:
        opts["icc_profile"] = icc
    if exif:
        opts["exif"] = exif
    if xmp:
        opts["xmp"] = xmp.encode("utf-8") if isinstance(xmp, str) else xmp

    out = io.BytesIO()
    prepared.save(out, "WEBP", **opts)
    return out.getvalue(), prepared, (width, height)


def thumb(im: Image.Image, size: tuple[int, int]) -> bytes:
    """Scaled onto white, RGB bytes."""
    im = im.convert("RGBA").resize(size, Image.BOX)
    bg = Image.new("RGBA", size, (255, 255, 255, 255))
    return Image.alpha_composite(bg, im).convert("RGB").tobytes()


def pixel_score(source: Image.Image, webp: bytes) -> dict:
    """Worst-row and mean difference between the original and the WebP (0..1), as in the plugin."""
    decoded = Image.open(io.BytesIO(webp))
    decoded.load()
    if decoded.size != source.size:
        return {"row": 1.0, "mean": 1.0}
    w, h = source.size
    scale = min(1.0, CHECK_SIZE / max(w, h))
    tw, th = max(1, round(w * scale)), max(1, round(h * scale))
    a, b = thumb(source, (tw, th)), thumb(decoded, (tw, th))
    per = tw * 3
    worst = total = 0.0
    for y in range(th):
        row = sum(abs(a[i] - b[i]) for i in range(y * per, (y + 1) * per)) / (per * 255)
        worst = max(worst, row)
        total += row
    return {"row": worst, "mean": total / th}


# --------------------------------------------------------------------------- Main


def kb(n: int) -> str:
    return f"{n / 1024:,.0f} KB" if n < 10 * 1024 * 1024 else f"{n / 1048576:,.1f} MB"


def duration(seconds: float) -> str:
    seconds = int(seconds)
    if seconds < 60:
        return f"{seconds}s"
    if seconds < 3600:
        return f"{seconds // 60}m {seconds % 60:02d}s"
    return f"{seconds // 3600}h {seconds % 3600 // 60:02d}m"


def live_terminal() -> bool:
    """Whether a status line can be redrawn in place (console, or Git Bash/mintty pipe)."""
    try:
        if sys.stdout.isatty():
            return True
        mode = os.fstat(sys.stdout.fileno()).st_mode
    except (OSError, ValueError, AttributeError):
        return False
    # mintty (Git Bash) gives Windows programs a pipe instead of a console.
    return bool(os.environ.get("MSYSTEM")) and stat.S_ISFIFO(mode)


class Progress:
    """Counters shared by the workers, per-file lines and a status line that stays at the bottom."""

    PLAIN_EVERY = 15.0  # Seconds between status lines when the output is not a live terminal.

    def __init__(self, files_per_image: dict, live: bool):
        self.lock = threading.Lock()
        self.live = live
        self.left = dict(files_per_image)  # Files still to do, per attachment.
        self.total_files = sum(files_per_image.values())
        self.total_images = len(files_per_image)
        self.width = len(str(self.total_files))
        self.done = self.ok = self.skipped = self.failed = 0
        self.images_done = 0
        self.before = self.after = 0
        self.failures: list = []
        self.skips: dict = {}
        self.start = time.monotonic()
        self.last_plain = self.start
        self.shown = 0  # Length of the status line currently on screen.

    # -- events from workers --------------------------------------------------------

    def file_done(self, aid: int, rel: str, outcome: str, detail: str, before: int = 0, after: int = 0) -> None:
        with self.lock:
            self.done += 1
            if outcome == "ok":
                self.ok += 1
                self.before += before
                self.after += after
            elif outcome == "skip":
                self.skipped += 1
                self.skips[detail] = self.skips.get(detail, 0) + 1
            else:
                self.failed += 1
                self.failures.append(f"#{aid} {rel}: {detail}")
            self.left[aid] -= 1
            if self.left[aid] == 0:
                self.images_done += 1
            tag = {"ok": "ok  ", "skip": "skip", "fail": "FAIL"}[outcome]
            sep = "  " if outcome == "ok" else ": "
            self._print(f"[{self.done:>{self.width}}/{self.total_files}] {tag}  #{aid} {rel}{sep}{detail}")

    def tick(self) -> None:
        """Refreshes the time shown in the status line (called by the main thread)."""
        with self.lock:
            if self.live:
                self._draw()
            elif time.monotonic() - self.last_plain >= self.PLAIN_EVERY and self.done < self.total_files:
                self.last_plain = time.monotonic()
                print("  -- " + self.status(), flush=True)

    def message(self, text: str) -> None:
        with self.lock:
            self._print(text)

    def finish(self) -> None:
        with self.lock:
            self._clear()

    # -- drawing --------------------------------------------------------------------

    def status(self) -> str:
        elapsed = time.monotonic() - self.start
        pct = self.done * 100 // self.total_files if self.total_files else 100
        parts = [
            f"Files {self.done}/{self.total_files} ({pct}%)",
            f"Images {self.images_done}/{self.total_images}",
            f"ok {self.ok}, skipped {self.skipped}, failed {self.failed}",
        ]
        if self.before:
            parts.append(f"{kb(self.before)} -> {kb(self.after)}")
        parts.append(duration(elapsed))
        if 3 <= self.done < self.total_files and elapsed >= 5:
            parts.append("~" + duration(elapsed / self.done * (self.total_files - self.done)) + " left")
        return " | ".join(parts)

    def _print(self, line: str) -> None:
        self._clear()
        print(line, flush=True)
        if self.live:
            self._draw()

    def _draw(self) -> None:
        cols = max(20, shutil.get_terminal_size((100, 20)).columns - 1)
        text = self.status()[:cols]
        pad = " " * max(0, self.shown - len(text))
        sys.stdout.write("\r" + text + pad)
        sys.stdout.flush()
        self.shown = len(text)

    def _clear(self) -> None:
        if self.live and self.shown:
            sys.stdout.write("\r" + " " * self.shown + "\r")
            sys.stdout.flush()
            self.shown = 0


def process(site: Site, aid: int, f: dict, settings: dict, args) -> tuple:
    """Downloads, encodes, checks and uploads one file. Returns (detail, bytes before, bytes after)."""
    rel = f["rel"]
    status, headers, src = site.call("GET", "/wpmig/v1/offload/source", {"attachment": aid, "rel": rel})
    if status >= 400:
        raise Failure(error_text(status, parse_json(src), src))
    sha1 = hashlib.sha1(src).hexdigest()
    expected = headers.get("X-WPMig-SHA1")
    if expected and expected.lower() != sha1:
        raise Failure("download was altered on the way (checksum differs); is a CDN or security plugin rewriting it?")

    webp, prepared, size = encode(src, settings)
    score = pixel_score(prepared, webp)
    if score["row"] > MAX_ROW_ERROR or score["mean"] > MAX_MEAN_ERROR:
        raise Failure(f"encoded image does not match the original (row {score['row']:.3f}, mean {score['mean']:.3f})")

    if args.save:
        dest = os.path.join(args.save, *rel.split("/"))
        dest = os.path.splitext(dest)[0] + ".webp"
        os.makedirs(os.path.dirname(dest), exist_ok=True)
        with open(dest, "wb") as fh:
            fh.write(webp)

    if not args.dry_run:
        status, _, data = site.call(
            "POST", "/wpmig/v1/offload/upload", {"attachment": aid, "rel": rel, "sha1": sha1},
            body=webp, content_type="image/webp",
        )
        if status >= 400:
            raise Failure("upload refused: " + error_text(status, parse_json(data), data))

    verb = "checked" if args.dry_run else "uploaded"
    return f"{size[0]}x{size[1]}  {kb(len(src))} -> {kb(len(webp))}  {verb}", len(src), len(webp)


def scan(site: Site, only, force: bool, live: bool) -> dict:
    """Lists everything to do before starting, so progress can show totals."""
    jobs: list = []
    per_image: dict = {}
    already = missing = 0
    skips: dict = {}
    after = seen = 0
    while True:
        page = site.json("GET", "/wpmig/v1/offload/files", {"after": after, "limit": 100})
        for att in page["attachments"]:
            aid = int(att["id"])
            if only is not None and aid not in only:
                continue
            seen += 1
            if "skip" in att:
                skips[att["skip"]] = skips.get(att["skip"], 0) + 1
                continue
            for f in att["files"]:
                if f.get("missing"):
                    missing += 1
                elif f.get("precoded") and not force:
                    already += 1
                else:
                    jobs.append((aid, f))
                    per_image[aid] = per_image.get(aid, 0) + 1
        if live:
            sys.stdout.write(f"\rScanning the Media Library... {seen} images, {len(jobs)} files to do")
            sys.stdout.flush()
        after = int(page.get("next_after") or 0)
        if not after:
            break
    if live:
        sys.stdout.write("\r" + " " * 75 + "\r")
        sys.stdout.flush()
    return {"jobs": jobs, "per_image": per_image, "already": already, "missing": missing, "skips": skips}


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Encode WebP files locally for the WebP Migrator plugin and upload them.",
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog=__doc__.split("Examples:")[1] if "Examples:" in __doc__ else None,
    )
    parser.add_argument("--site", required=True, help="Site address, e.g. https://example.com")
    parser.add_argument("--user", required=True, help="Administrator user name")
    parser.add_argument("--app-password", help="Application Password (prefer the WPMIG_APP_PASSWORD variable)")
    parser.add_argument("--workers", type=int, default=4, help="Files processed in parallel (default 4)")
    parser.add_argument("--only", help="Comma-separated attachment IDs")
    parser.add_argument("--force", action="store_true", help="Encode again files already uploaded")
    parser.add_argument("--dry-run", action="store_true", help="Encode and check, do not upload")
    parser.add_argument("--save", metavar="DIR", help="Also save every WebP into this folder")
    parser.add_argument("--clear", action="store_true", help="Delete every WebP uploaded to the site, then exit")
    parser.add_argument("--plain", action="store_true", help="No live status line (a progress line every 15 s instead)")
    parser.add_argument("--no-keepalive", action="store_true", help="Open a new connection for every request (slower)")
    parser.add_argument("--timeout", type=int, default=120, help="HTTP timeout in seconds (default 120)")
    parser.add_argument("--insecure", action="store_true", help="Do not verify the TLS certificate (local test sites only)")
    args = parser.parse_args()

    if not features.check("webp"):
        sys.exit("This Pillow build has no WebP support. Install a current Pillow: pip install -U pillow")

    password = args.app_password or os.environ.get("WPMIG_APP_PASSWORD") or getpass.getpass("Application Password: ")
    site = Site(args.site, args.user, password, args.insecure, args.timeout, keepalive=not args.no_keepalive)
    only = {int(x) for x in args.only.split(",") if x.strip()} if args.only else None
    live = live_terminal() and not args.plain
    workers = max(1, args.workers)

    try:
        if args.clear:
            res = site.json("DELETE", "/wpmig/v1/offload")
            print(f"Deleted {res.get('deleted', 0)} uploaded WebP files from the site.")
            return 0
        first = site.json("GET", "/wpmig/v1/offload/files", {"after": 0, "limit": 1})
    except Failure as err:
        msg = str(err)
        if "rest_no_route" in msg:
            msg += "\nThe plugin on the site is too old for local encoding; update WebP Migrator first."
        elif "HTTP 401" in msg or "HTTP 403" in msg:
            msg += ("\nCheck the user name and Application Password, that the user is an administrator,"
                    " and that the host passes the Authorization header to PHP.")
        sys.exit(msg)

    settings = first["settings"]
    print(f"WebP Migrator local encoder {VERSION} (Pillow {Image.__version__}, libwebp {features.version('webp')})")
    print(f"Site settings: quality {settings['quality']}, lossless PNG/GIF {'on' if settings['lossless'] else 'off'}, "
          f"limit {settings['max_megapixels']} MP.")
    if args.dry_run:
        print("Dry run: nothing is uploaded.")

    try:
        found = scan(site, only, args.force, live)
    except Failure as err:
        sys.exit(f"\nCould not list the images: {err}")
    jobs = found["jobs"]
    print(f"To do: {len(found['per_image'])} images, {len(jobs)} files. Already uploaded earlier: {found['already']} files. "
          f"Missing on the server: {found['missing']}. Images not converted: {sum(found['skips'].values())}.")
    for reason, count in sorted(found["skips"].items()):
        print(f"  not converted {count:>5}  {reason}")
    if not jobs:
        print("Nothing to do.")
        return 0
    print(f"Working with {workers} parallel workers. Press Ctrl+C to stop; running the command again continues.\n")

    progress = Progress(found["per_image"], live)
    stop = threading.Event()

    def run(job):
        aid, f = job
        if stop.is_set():
            return
        try:
            detail, before, after = process(site, aid, f, settings, args)
            progress.file_done(aid, f["rel"], "ok", detail, before, after)
        except Skip as err:
            progress.file_done(aid, f["rel"], "skip", str(err))
        except Failure as err:
            progress.file_done(aid, f["rel"], "fail", str(err))
        except Exception as err:  # noqa: BLE001 - report and continue with the next file.
            progress.file_done(aid, f["rel"], "fail", f"{type(err).__name__}: {err}")

    interrupted = False
    pool = concurrent.futures.ThreadPoolExecutor(max_workers=workers)
    futures = [pool.submit(run, job) for job in jobs]
    try:
        pending = set(futures)
        while pending:
            # Short waits keep Ctrl+C responsive on Windows and refresh the time shown.
            _, pending = concurrent.futures.wait(pending, timeout=0.5)
            progress.tick()
    except KeyboardInterrupt:
        interrupted = True
        stop.set()
        for fut in futures:
            fut.cancel()
        progress.message("Stopping: finishing the files in progress...")
    pool.shutdown(wait=True)
    site.close()
    progress.finish()

    elapsed = duration(time.monotonic() - progress.start)
    print("")
    done = "Checked" if args.dry_run else "Uploaded"
    saved = f" ({kb(progress.before)} -> {kb(progress.after)})" if progress.ok else ""
    print(f"{done}: {progress.ok} of {len(jobs)} files{saved} in {elapsed}. "
          f"Images complete: {progress.images_done}/{progress.total_images}. "
          f"Skipped: {progress.skipped}. Failed: {progress.failed}.")
    reconnects = f", {site.reconnects} reconnected after the server closed them" if site.reconnects else ""
    print(f"Connections: {site.opened} opened for {site.requests} requests{reconnects}.")
    for reason, count in sorted(progress.skips.items()):
        print(f"  skipped {count:>5}  {reason}")
    if progress.failures:
        print(f"Failed: {len(progress.failures)} files (the server will encode these itself):")
        for line in progress.failures:
            print("  " + line)
    if interrupted:
        print(f"\nStopped early: {len(jobs) - progress.done} files not processed. Run the same command again to continue.")
        return 130
    if not args.dry_run and progress.ok:
        print("\nNext: start the migration (wp-admin > WebP Migrator, or 'wp webp-migrator start').")
        print("The run uses the uploaded files; its log shows 'Used N WebP files encoded on another computer'.")
    return 1 if progress.failures else 0


if __name__ == "__main__":
    sys.exit(main())
