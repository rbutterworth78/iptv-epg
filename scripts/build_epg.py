#!/usr/bin/env python3
"""Fetch, validate, merge, prune, and compress XMLTV EPG feeds.

Designed for low memory usage via streaming XML parsing (iterparse) and high
reliability via per-source fallback caching and pre-publish validation gates.
"""

from __future__ import annotations

import argparse
import gzip
import http.cookiejar
import json
import logging
import os
import shutil
import sys
import tempfile
import time
import urllib.error
import urllib.request
import xml.etree.ElementTree as ET
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
    datefmt="%Y-%m-%d %H:%M:%S",
)
log = logging.getLogger("build_epg")

CHUNK_SIZE = 1024 * 1024  # 1 MiB


def parse_xmltv_time(raw: str | None) -> datetime | None:
    """Parse an XMLTV timestamp like '20261230235900 +0000' into UTC datetime."""
    if not raw:
        return None
    text = raw.strip()
    if not text:
        return None

    parts = text.split()
    dt_part = parts[0]
    tz_part = parts[1] if len(parts) > 1 else "+0000"

    # Pad partial timestamps (e.g. YYYYMMDDHHMM) to 14 digits
    if len(dt_part) < 14:
        dt_part = dt_part.ljust(14, "0")
    else:
        dt_part = dt_part[:14]

    try:
        dt = datetime.strptime(dt_part, "%Y%m%d%H%M%S")
    except ValueError:
        return None

    # Parse timezone offset (+HHMM, -HHMM, or Z/UTC)
    if tz_part.upper() in ("Z", "UTC", "GMT"):
        tz = timezone.utc
    elif len(tz_part) == 5 and tz_part[0] in ("+", "-") and tz_part[1:].isdigit():
        sign = 1 if tz_part[0] == "+" else -1
        hours = int(tz_part[1:3])
        minutes = int(tz_part[3:5])
        tz = timezone(timedelta(minutes=sign * (hours * 60 + minutes)))
    else:
        tz = timezone.utc

    return dt.replace(tzinfo=tz).astimezone(timezone.utc)


def format_bytes(size: int) -> str:
    """Format byte size as a human-readable string."""
    value = float(size)
    for unit in ("B", "KB", "MB", "GB"):
        if value < 1024.0 or unit == "GB":
            return f"{value:.2f} {unit}"
        value /= 1024.0
    return f"{size} B"


def download_source(
    url: str,
    dest_xml_path: Path,
    timeout: int,
    max_retries: int,
    backoff: int,
    user_agent: str,
) -> tuple[bool, str | None]:
    """Download a source XML (or gzipped XML) with retries and cookie/redirect support."""
    cookie_jar = http.cookiejar.CookieJar()
    opener = urllib.request.build_opener(
        urllib.request.HTTPCookieProcessor(cookie_jar),
        urllib.request.HTTPRedirectHandler(),
    )

    last_err: str | None = None
    for attempt in range(1, max_retries + 1):
        tmp_download = dest_xml_path.with_suffix(".download")
        try:
            log.info("Downloading %s (attempt %d/%d)...", url, attempt, max_retries)
            req = urllib.request.Request(
                url,
                headers={
                    "User-Agent": user_agent,
                    "Accept": "application/xml, text/xml, */*;q=0.8",
                    "Accept-Encoding": "gzip",
                },
            )
            with opener.open(req, timeout=timeout) as resp:
                status = getattr(resp, "status", 200)
                if status != 200:
                    raise RuntimeError(f"Unexpected HTTP status {status}")

                content_encoding = (resp.headers.get("Content-Encoding") or "").lower()
                is_gz_stream = "gzip" in content_encoding or url.lower().endswith(".gz")

                with open(tmp_download, "wb") as out_f:
                    if is_gz_stream:
                        with gzip.GzipFile(fileobj=resp) as gz_f:
                            shutil.copyfileobj(gz_f, out_f, length=CHUNK_SIZE)
                    else:
                        # Peek first two bytes in case server sent raw gzip without header
                        first = resp.read(2)
                        if first == b"\x1f\x8b":
                            raw_tmp = dest_xml_path.with_suffix(".rawgz")
                            with open(raw_tmp, "wb") as rf:
                                rf.write(first)
                                shutil.copyfileobj(resp, rf, length=CHUNK_SIZE)
                            with gzip.open(raw_tmp, "rb") as gz_f:
                                shutil.copyfileobj(gz_f, out_f, length=CHUNK_SIZE)
                            raw_tmp.unlink(missing_ok=True)
                        else:
                            out_f.write(first)
                            shutil.copyfileobj(resp, out_f, length=CHUNK_SIZE)

            size = tmp_download.stat().st_size
            if size < 128:
                raise RuntimeError(f"Downloaded file too small ({size} bytes)")

            tmp_download.replace(dest_xml_path)
            log.info("Downloaded %s (%s)", url, format_bytes(size))
            return True, None
        except Exception as exc:
            last_err = str(exc)
            log.warning("Download failed for %s (attempt %d/%d): %s", url, attempt, max_retries, exc)
            tmp_download.unlink(missing_ok=True)
            if attempt < max_retries:
                sleep_s = backoff * attempt
                time.sleep(sleep_s)

    return False, last_err


def validate_single_xml(xml_path: Path) -> tuple[bool, int, int, str | None]:
    """Stream-validate an XMLTV file and count channels & programmes."""
    channels = 0
    programmes = 0
    root_tag: str | None = None
    depth = 0
    root_elem: ET.Element | None = None

    try:
        for event, elem in ET.iterparse(xml_path, events=("start", "end")):
            if event == "start":
                if depth == 0:
                    root_tag = elem.tag
                    root_elem = elem
                depth += 1
            else:
                depth -= 1
                if depth == 1:
                    if elem.tag == "channel":
                        channels += 1
                    elif elem.tag == "programme":
                        programmes += 1
                    elem.clear()
                    if root_elem is not None:
                        root_elem.clear()
    except ET.ParseError as exc:
        return False, 0, 0, f"XML parse error: {exc}"
    except Exception as exc:
        return False, 0, 0, f"Read error: {exc}"

    if root_tag != "tv":
        return False, 0, 0, f"Unexpected root element <{root_tag}> (expected <tv>)"
    if channels == 0 or programmes == 0:
        return False, channels, programmes, f"Insufficient data (channels={channels}, programmes={programmes})"

    return True, channels, programmes, None


def save_to_cache(xml_path: Path, cache_gz_path: Path) -> None:
    """Compress and atomically store a validated source XML in the cache directory."""
    cache_gz_path.parent.mkdir(parents=True, exist_ok=True)
    tmp_gz = cache_gz_path.with_suffix(".gz.tmp")
    with open(xml_path, "rb") as src_f, gzip.open(tmp_gz, "wb", compresslevel=6) as dst_f:
        shutil.copyfileobj(src_f, dst_f, length=CHUNK_SIZE)
    tmp_gz.replace(cache_gz_path)


def restore_from_cache(cache_gz_path: Path, dest_xml_path: Path) -> bool:
    """Decompress a cached source XML if available."""
    if not cache_gz_path.is_file():
        return False
    tmp_xml = dest_xml_path.with_suffix(".cache.tmp")
    try:
        with gzip.open(cache_gz_path, "rb") as src_f, open(tmp_xml, "wb") as dst_f:
            shutil.copyfileobj(src_f, dst_f, length=CHUNK_SIZE)
        tmp_xml.replace(dest_xml_path)
        return True
    except Exception as exc:
        log.warning("Failed to restore cache %s: %s", cache_gz_path, exc)
        tmp_xml.unlink(missing_ok=True)
        return False


def merge_sources(
    active_sources: list[dict[str, Any]],
    out_xml_path: Path,
    out_gz_path: Path,
    generator_name: str,
    generator_url: str,
    now_utc: datetime,
    retain_past_hours: int,
) -> dict[str, Any]:
    """Stream-merge validated XMLTV files into guide.xml and guide.xml.gz."""
    cutoff_utc = now_utc - timedelta(hours=retain_past_hours)

    seen_channels: set[str] = set()
    seen_programmes: set[tuple[str, str]] = set()

    total_channels = 0
    duplicate_channels = 0
    total_programmes = 0
    duplicate_programmes = 0
    pruned_past_programmes = 0
    max_stop_utc: datetime | None = None
    min_start_utc: datetime | None = None

    with tempfile.TemporaryDirectory(prefix="epg_merge_") as tmp_dir:
        channels_tmp = Path(tmp_dir) / "channels.part"
        programmes_tmp = Path(tmp_dir) / "programmes.part"

        with open(channels_tmp, "wb") as ch_out, open(programmes_tmp, "wb") as pr_out:
            for src in active_sources:
                src_id = src["id"]
                xml_path: Path = src["xml_path"]
                src_ch_added = 0
                src_pr_added = 0

                log.info("Merging source '%s' (%s)...", src_id, xml_path.name)
                depth = 0
                root_elem: ET.Element | None = None

                for event, elem in ET.iterparse(xml_path, events=("start", "end")):
                    if event == "start":
                        if depth == 0:
                            root_elem = elem
                        depth += 1
                    else:
                        depth -= 1
                        if depth == 1:
                            if elem.tag == "channel":
                                cid = (elem.get("id") or "").strip()
                                if cid:
                                    if cid not in seen_channels:
                                        seen_channels.add(cid)
                                        elem.tail = None
                                        ch_out.write(b"  ")
                                        ch_out.write(ET.tostring(elem, encoding="utf-8"))
                                        ch_out.write(b"\n")
                                        total_channels += 1
                                        src_ch_added += 1
                                    else:
                                        duplicate_channels += 1
                            elif elem.tag == "programme":
                                cid = (elem.get("channel") or "").strip()
                                start_raw = (elem.get("start") or "").strip()
                                stop_raw = (elem.get("stop") or "").strip()

                                start_dt = parse_xmltv_time(start_raw)
                                stop_dt = parse_xmltv_time(stop_raw) or start_dt

                                if stop_dt is not None and stop_dt < cutoff_utc:
                                    pruned_past_programmes += 1
                                elif cid and start_raw:
                                    key = (cid, start_raw)
                                    if key not in seen_programmes:
                                        seen_programmes.add(key)
                                        elem.tail = None
                                        pr_out.write(b"  ")
                                        pr_out.write(ET.tostring(elem, encoding="utf-8"))
                                        pr_out.write(b"\n")
                                        total_programmes += 1
                                        src_pr_added += 1

                                        if start_dt is not None and (min_start_utc is None or start_dt < min_start_utc):
                                            min_start_utc = start_dt
                                        if stop_dt is not None and (max_stop_utc is None or stop_dt > max_stop_utc):
                                            max_stop_utc = stop_dt
                                    else:
                                        duplicate_programmes += 1

                            elem.clear()
                            if root_elem is not None:
                                root_elem.clear()

                src["merged_channels"] = src_ch_added
                src["merged_programmes"] = src_pr_added
                log.info(
                    "Merged '%s': +%d channels, +%d programmes",
                    src_id,
                    src_ch_added,
                    src_pr_added,
                )

        # Assemble final guide.xml and guide.xml.gz in one pass
        out_xml_path.parent.mkdir(parents=True, exist_ok=True)
        tmp_xml = out_xml_path.with_suffix(".xml.tmp")
        tmp_gz = out_gz_path.with_suffix(".gz.tmp")

        header = (
            '<?xml version="1.0" encoding="UTF-8"?>\n'
            f'<tv generator-info-name="{generator_name}" '
            f'generator-info-url="{generator_url}">\n'
        ).encode("utf-8")
        footer = b"</tv>\n"

        log.info("Writing %s and %s...", out_xml_path.name, out_gz_path.name)
        with (
            open(tmp_xml, "wb") as xml_f,
            gzip.open(tmp_gz, "wb", compresslevel=9) as gz_f,
        ):
            xml_f.write(header)
            gz_f.write(header)

            for part_path in (channels_tmp, programmes_tmp):
                with open(part_path, "rb") as part_f:
                    while True:
                        chunk = part_f.read(CHUNK_SIZE)
                        if not chunk:
                            break
                        xml_f.write(chunk)
                        gz_f.write(chunk)

            xml_f.write(footer)
            gz_f.write(footer)

        # Verify output XML is well-formed before swapping into place
        log.info("Validating assembled XML well-formedness...")
        ok, v_ch, v_pr, err = validate_single_xml(tmp_xml)
        if not ok:
            tmp_xml.unlink(missing_ok=True)
            tmp_gz.unlink(missing_ok=True)
            raise RuntimeError(f"Merged guide failed XML validation: {err}")

        tmp_xml.replace(out_xml_path)
        tmp_gz.replace(out_gz_path)

    future_hours = (
        round((max_stop_utc - now_utc).total_seconds() / 3600.0, 1)
        if max_stop_utc is not None
        else 0.0
    )

    return {
        "total_channels": total_channels,
        "verified_channels": v_ch,
        "duplicate_channels_skipped": duplicate_channels,
        "total_programmes": total_programmes,
        "verified_programmes": v_pr,
        "duplicate_programmes_skipped": duplicate_programmes,
        "pruned_past_programmes": pruned_past_programmes,
        "min_start_utc": min_start_utc.isoformat() if min_start_utc else None,
        "max_stop_utc": max_stop_utc.isoformat() if max_stop_utc else None,
        "future_coverage_hours": future_hours,
        "xml_bytes": out_xml_path.stat().st_size,
        "gz_bytes": out_gz_path.stat().st_size,
    }


def write_release_notes(status: dict[str, Any], path: Path) -> None:
    """Write a clean Markdown summary for the GitHub Release body."""
    m = status["metrics"]
    lines = [
        "## Combined IPTV EPG Guide (CA + US + UK)",
        "",
        f"**Last updated (UTC):** `{status['built_at_utc']}`",
        "",
        "### Guide Stats",
        f"- **Channels:** {m['total_channels']:,}",
        f"- **Programmes:** {m['total_programmes']:,} (pruned {m['pruned_past_programmes']:,} expired)",
        f"- **Future coverage:** ~{m['future_coverage_hours']} hours (through `{m['max_stop_utc']}`)",
        f"- **File sizes:** `guide.xml.gz` = **{format_bytes(m['gz_bytes'])}** | `guide.xml` = **{format_bytes(m['xml_bytes'])}**",
        "",
        "### Source Health",
        "| Source | Status | Channels (Raw) | Programmes (Raw) | Notes |",
        "| :--- | :--- | ---: | ---: | :--- |",
    ]
    for s in status["sources"]:
        badge = "Fresh" if s["status"] == "fresh" else ("Cached Fallback" if s["status"] == "cached" else "Failed")
        note = s.get("error") or "OK"
        lines.append(
            f"| {s['name']} (`{s['id']}`) | {badge} | {s['raw_channels']:,} | {s['raw_programmes']:,} | {note} |"
        )
    lines.append("")
    path.write_text("\n".join(lines), encoding="utf-8")


def write_status_html(status: dict[str, Any], repo_slug: str, path: Path) -> None:
    """Generate a lightweight static status page for GitHub Pages."""
    m = status["metrics"]
    gz_release_url = f"https://github.com/{repo_slug}/releases/download/latest/guide.xml.gz"
    xml_release_url = f"https://github.com/{repo_slug}/releases/download/latest/guide.xml"

    rows_html = []
    for s in status["sources"]:
        st = s["status"]
        color = "#16a34a" if st == "fresh" else ("#d97706" if st == "cached" else "#dc2626")
        label = "Fresh" if st == "fresh" else ("Cached Fallback" if st == "cached" else "Failed")
        note = (s.get("error") or "OK").replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;")
        rows_html.append(
            f"<tr>"
            f"<td><strong>{s['name']}</strong> <code>{s['id']}</code></td>"
            f"<td><span class='badge' style='background:{color}'>{label}</span></td>"
            f"<td>{s['raw_channels']:,}</td>"
            f"<td>{s['raw_programmes']:,}</td>"
            f"<td>{note}</td>"
            f"</tr>"
        )

    html = f"""<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>IPTV EPG Guide Status</title>
  <style>
    :root {{ color-scheme: dark light; font-family: system-ui, -apple-system, sans-serif; }}
    body {{ max-width: 820px; margin: 2rem auto; padding: 0 1rem; line-height: 1.5; }}
    .card {{ border: 1px solid #8884; border-radius: 10px; padding: 1.25rem; margin-bottom: 1.25rem; }}
    .grid {{ display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 0.75rem; }}
    .stat {{ padding: 0.75rem; border-radius: 8px; background: #8881; }}
    .stat .label {{ font-size: 0.8rem; opacity: 0.75; }}
    .stat .val {{ font-size: 1.25rem; font-weight: 700; }}
    code {{ background: #8882; padding: 0.15rem 0.35rem; border-radius: 4px; word-break: break-all; }}
    table {{ width: 100%; border-collapse: collapse; margin-top: 0.5rem; }}
    th, td {{ text-align: left; padding: 0.5rem; border-bottom: 1px solid #8883; }}
    .badge {{ color: #fff; padding: 0.15rem 0.5rem; border-radius: 999px; font-size: 0.8rem; font-weight: 600; }}
  </style>
</head>
<body>
  <h1>IPTV EPG Guide (CA + US + UK)</h1>
  <p>Last updated: <code>{status['built_at_utc']}</code> &middot; Rebuilds automatically every 12 hours.</p>

  <div class="card">
    <h2>Download URLs for Your IPTV Player</h2>
    <ul>
      <li><strong>Recommended — Compressed (<code>.xml.gz</code>):</strong> <a href="{gz_release_url}"><code>{gz_release_url}</code></a> ({format_bytes(m['gz_bytes'])})</li>
      <li><strong>Uncompressed XML (<code>.xml</code> — fallback):</strong> <a href="{xml_release_url}"><code>{xml_release_url}</code></a> ({format_bytes(m['xml_bytes'])})</li>
      <li><strong>Machine-readable status:</strong> <a href="status.json"><code>status.json</code></a></li>
    </ul>
  </div>

  <div class="card">
    <h2>Latest Build Metrics</h2>
    <div class="grid">
      <div class="stat"><div class="label">Channels</div><div class="val">{m['total_channels']:,}</div></div>
      <div class="stat"><div class="label">Programmes</div><div class="val">{m['total_programmes']:,}</div></div>
      <div class="stat"><div class="label">Future Coverage</div><div class="val">{m['future_coverage_hours']}h</div></div>
      <div class="stat"><div class="label">Compressed Size</div><div class="val">{format_bytes(m['gz_bytes'])}</div></div>
    </div>
  </div>

  <div class="card">
    <h2>Upstream Source Health</h2>
    <table>
      <thead><tr><th>Source</th><th>Status</th><th>Channels</th><th>Programmes</th><th>Details</th></tr></thead>
      <tbody>{''.join(rows_html)}</tbody>
    </table>
  </div>
</body>
</html>
"""
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(html, encoding="utf-8")


def main() -> int:
    parser = argparse.ArgumentParser(description="Compile and validate combined XMLTV EPG feed.")
    parser.add_argument("--config", type=Path, default=Path("config.json"), help="Path to config.json")
    parser.add_argument("--cache-dir", type=Path, default=Path(".cache"), help="Directory for per-source fallback cache")
    parser.add_argument("--out-dir", type=Path, default=Path("dist"), help="Output directory for compiled files")
    parser.add_argument("--repo-slug", type=str, default=os.environ.get("GITHUB_REPOSITORY", "rbutterworth78/iptv-epg"))
    args = parser.parse_args()

    cfg = json.loads(args.config.read_text(encoding="utf-8"))
    fetch_cfg = cfg.get("fetch", {})
    merge_cfg = cfg.get("merge", {})
    val_cfg = cfg.get("validation", {})

    timeout = int(fetch_cfg.get("timeout_seconds", 120))
    max_retries = int(fetch_cfg.get("max_retries", 3))
    backoff = int(fetch_cfg.get("retry_backoff_seconds", 5))
    user_agent = str(fetch_cfg.get("user_agent", "iptv-epg-compiler/1.0"))
    retain_past_hours = int(merge_cfg.get("retain_past_hours", 24))

    args.cache_dir.mkdir(parents=True, exist_ok=True)
    args.out_dir.mkdir(parents=True, exist_ok=True)

    now_utc = datetime.now(timezone.utc)
    previous_status_path = args.cache_dir / "previous_status.json"
    previous_status: dict[str, Any] | None = None
    if previous_status_path.is_file():
        try:
            previous_status = json.loads(previous_status_path.read_text(encoding="utf-8"))
        except Exception:
            previous_status = None

    source_reports: list[dict[str, Any]] = []
    active_sources: list[dict[str, Any]] = []
    updated_cache_ids: list[str] = []

    with tempfile.TemporaryDirectory(prefix="epg_work_") as work_dir_str:
        work_dir = Path(work_dir_str)

        for src in cfg["sources"]:
            src_id = src["id"]
            src_name = src.get("name", src_id)
            src_url = src["url"]
            work_xml = work_dir / f"{src_id}.xml"
            cache_gz = args.cache_dir / f"source-{src_id}.xml.gz"

            report: dict[str, Any] = {
                "id": src_id,
                "name": src_name,
                "url": src_url,
                "status": "failed",
                "raw_channels": 0,
                "raw_programmes": 0,
                "error": None,
            }

            dl_ok, dl_err = download_source(
                url=src_url,
                dest_xml_path=work_xml,
                timeout=timeout,
                max_retries=max_retries,
                backoff=backoff,
                user_agent=user_agent,
            )

            if dl_ok:
                valid, ch_cnt, pr_cnt, val_err = validate_single_xml(work_xml)
                if valid:
                    save_to_cache(work_xml, cache_gz)
                    updated_cache_ids.append(src_id)
                    report.update(
                        status="fresh",
                        raw_channels=ch_cnt,
                        raw_programmes=pr_cnt,
                        error=None,
                    )
                    active_sources.append({"id": src_id, "name": src_name, "xml_path": work_xml})
                    source_reports.append(report)
                    log.info("Source '%s' fresh & valid (%d channels, %d programmes)", src_id, ch_cnt, pr_cnt)
                    continue
                else:
                    dl_err = f"Validation failed: {val_err}"
                    log.warning("Source '%s' downloaded but invalid: %s", src_id, val_err)

            # Fallback to last known-good cached copy
            log.warning("Attempting cached fallback for source '%s'...", src_id)
            if restore_from_cache(cache_gz, work_xml):
                valid, ch_cnt, pr_cnt, val_err = validate_single_xml(work_xml)
                if valid:
                    report.update(
                        status="cached",
                        raw_channels=ch_cnt,
                        raw_programmes=pr_cnt,
                        error=f"Used cached copy ({dl_err})",
                    )
                    active_sources.append({"id": src_id, "name": src_name, "xml_path": work_xml})
                    source_reports.append(report)
                    log.warning("Source '%s' recovered from cache (%d channels, %d programmes)", src_id, ch_cnt, pr_cnt)
                    continue
                else:
                    dl_err = f"{dl_err}; cache invalid: {val_err}"

            report["error"] = dl_err or "Unknown failure"
            source_reports.append(report)
            log.error("Source '%s' failed with no usable cache: %s", src_id, report["error"])

        min_sources_ok = int(val_cfg.get("min_sources_ok", 1))
        if len(active_sources) < min_sources_ok:
            log.error(
                "Aborting publish: only %d/%d sources succeeded (min_sources_ok=%d)",
                len(active_sources),
                len(cfg["sources"]),
                min_sources_ok,
            )
            return 1

        out_xml = args.out_dir / "guide.xml"
        out_gz = args.out_dir / "guide.xml.gz"

        metrics = merge_sources(
            active_sources=active_sources,
            out_xml_path=out_xml,
            out_gz_path=out_gz,
            generator_name=cfg.get("generator_name", "iptv-epg-compiler"),
            generator_url=cfg.get("generator_url", ""),
            now_utc=now_utc,
            retain_past_hours=retain_past_hours,
        )

    # Pre-publish validation gate
    failures: list[str] = []
    min_channels = int(val_cfg.get("min_channels", 100))
    min_programmes = int(val_cfg.get("min_programmes", 1000))
    min_future_hours = float(val_cfg.get("min_future_hours", 24))
    max_drop_ratio = float(val_cfg.get("max_channel_drop_ratio", 0.5))

    if metrics["total_channels"] < min_channels:
        failures.append(f"total_channels {metrics['total_channels']} < min_channels {min_channels}")
    if metrics["total_programmes"] < min_programmes:
        failures.append(f"total_programmes {metrics['total_programmes']} < min_programmes {min_programmes}")
    if metrics["future_coverage_hours"] < min_future_hours:
        failures.append(
            f"future_coverage_hours {metrics['future_coverage_hours']} < min_future_hours {min_future_hours}"
        )

    if previous_status and isinstance(previous_status.get("metrics"), dict):
        prev_ch = int(previous_status["metrics"].get("total_channels", 0))
        if prev_ch > 0:
            drop_ratio = (prev_ch - metrics["total_channels"]) / prev_ch
            if drop_ratio > max_drop_ratio:
                failures.append(
                    f"channel count dropped by {drop_ratio:.1%} ({prev_ch} -> {metrics['total_channels']}), "
                    f"exceeding max_channel_drop_ratio {max_drop_ratio:.0%}"
                )

    if failures:
        log.error("Validation gate FAILED — refusing to publish:")
        for reason in failures:
            log.error("  - %s", reason)
        return 1

    status_payload = {
        "built_at_utc": now_utc.strftime("%Y-%m-%dT%H:%M:%SZ"),
        "updated_cache_ids": updated_cache_ids,
        "metrics": metrics,
        "sources": source_reports,
    }

    status_path = args.out_dir / "status.json"
    status_path.write_text(json.dumps(status_payload, indent=2) + "\n", encoding="utf-8")
    previous_status_path.write_text(json.dumps(status_payload, indent=2) + "\n", encoding="utf-8")

    write_release_notes(status_payload, args.out_dir / "release_notes.md")

    # Prepare lightweight GitHub Pages status dashboard (status.json + index.html)
    # Guide files (.xml.gz and .xml) are served from GitHub Releases (2 GB/file limit).
    pages_dir = args.out_dir / "pages"
    pages_dir.mkdir(parents=True, exist_ok=True)
    shutil.copy2(status_path, pages_dir / "status.json")
    write_status_html(status_payload, args.repo_slug, pages_dir / "index.html")

    log.info(
        "SUCCESS: %d channels, %d programmes, %.1fh future coverage | guide.xml=%s, guide.xml.gz=%s",
        metrics["total_channels"],
        metrics["total_programmes"],
        metrics["future_coverage_hours"],
        format_bytes(metrics["xml_bytes"]),
        format_bytes(metrics["gz_bytes"]),
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
