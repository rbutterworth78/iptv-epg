# IPTV EPG Compiler (CA + US + UK)

Automatically fetches, validates, deduplicates, prunes, and combines XMLTV EPG feeds from Canada, the United States, and the United Kingdom every **12 hours** (`04:00` and `16:00 UTC`) via GitHub Actions.

## Live EPG URLs (Add to Your IPTV Player)

* **Recommended — Compressed (`.xml.gz`, ~90 MB):**
  `https://github.com/rbutterworth78/iptv-epg/releases/download/latest/guide.xml.gz`
* **Uncompressed (`.xml`, ~675 MB — use only if your player cannot read `.xml.gz`):**
  `https://github.com/rbutterworth78/iptv-epg/releases/download/latest/guide.xml`
* **Live Status Dashboard:**
  `https://rbutterworth78.github.io/iptv-epg/`

> **Tip:** Almost all modern IPTV apps (TiviMate, UHF, Kodi, Jellyfin, Plex, IPTV Smarters) support `.xml.gz` natively. Using `guide.xml.gz` reduces download size by ~87% and avoids player timeouts.

## Upstream Sources (Priority Order)
1. **Canada (`ca`):** `https://iptv-epg.org/files/epg-ca.xml`
2. **United States (`us`):** `https://iptv-epg.org/files/epg-us.xml`
3. **United Kingdom (`uk`):** `https://iptv-epg.org/files/epg-uk.xml`

## Reliability Features
* **Per-source fallback cache:** Each region's last known-good XML is cached in the `source-cache` release. If one upstream feed goes down or returns malformed XML, that region automatically falls back to its cached copy while the remaining regions update normally.
* **Pre-publish validation gate:** Every merged build is checked for XML well-formedness, minimum channel/programme counts, sudden channel drops (>50%), and at least 24 hours of future listings. If validation fails, the previously published guide stays live untouched.
* **Low-memory streaming merge:** Uses streaming XML parsing (`xml.etree.ElementTree.iterparse`), deduplicates channel IDs and programme slots, and prunes programmes that ended more than 24 hours ago.
* **Zero git bloat:** Compiled XML files are published as GitHub Release assets and GitHub Pages artifacts, never committed to git history.

## Manual Update
Go to the **Actions** tab → **Update IPTV EPG Guide** → **Run workflow**.

## Local Testing
```bash
python3 scripts/build_epg.py --config config.json --cache-dir .cache --out-dir dist
```
