# Self-Hosted IPTV EPG Compiler for Hostinger Shared Hosting (PHP CLI)

Runs 100% on your own Hostinger shared hosting account and domain—**no GitHub required**.

* **Peak RAM:** ~6 MB (safe on all Hostinger shared hosting plans)
* **Runtime:** ~1.5–2 minutes for all 3 feeds (~14,200 channels / ~1.36M programmes)
* **Dependencies:** None (uses built-in PHP 8+ `curl`, `xmlreader`, `libxml`, and `zlib`)
* **Disk usage:** ~900 MB total (~100 MB cache + ~93 MB `guide.xml.gz` + ~690 MB `guide.xml`). Set `"write_uncompressed_xml": false` in `config.json` to drop disk usage to ~200 MB if your IPTV player supports `.xml.gz`.

---

## Step 1: Find Your Hostinger Home Directory Path

In **hPanel → Advanced → Cron Jobs** (or **Files → File Manager**), note your Linux username (it usually looks like `u123456789`). Your paths will look like:

* **Private folder (outside web root):** `/home/u123456789/iptv-epg`
* **Public web folder:** `/home/u123456789/domains/yourdomain.com/public_html/epg`

*(Replace `u123456789` and `yourdomain.com` with your actual Hostinger username and domain.)*

---

## Step 2: Upload the Files in hPanel File Manager

1. Outside `public_html` (in your home directory `/home/u123456789/`), create a folder named **`iptv-epg`** and upload:
   * `private/build_epg.php` → `/home/u123456789/iptv-epg/build_epg.php`
   * `private/config.json` → `/home/u123456789/iptv-epg/config.json`
2. Open `config.json` in File Manager and replace `https://yourdomain.com/epg` with your actual domain URL.
3. Inside `public_html/`, create a folder named **`epg`** (`domains/yourdomain.com/public_html/epg/`) and upload:
   * `public/.htaccess` → `/home/u123456789/domains/yourdomain.com/public_html/epg/.htaccess`

---

## Step 3: Set Up the 12-Hour Cron Job in Hostinger hPanel

1. Go to **hPanel → Advanced → Cron Jobs**.
2. Choose **Type: Custom**.
3. Paste this command (replacing `u123456789` and `yourdomain.com`):

```bash
/usr/bin/php /home/u123456789/iptv-epg/build_epg.php --config=/home/u123456789/iptv-epg/config.json --cache-dir=/home/u123456789/iptv-epg/cache --out-dir=/home/u123456789/domains/yourdomain.com/public_html/epg --base-url=https://yourdomain.com/epg >> /home/u123456789/iptv-epg/cron.log 2>&1
```

4. Set the schedule to **Twice a day (every 12 hours)**:
   * Minute: `0`
   * Hour: `4,16`
   * Day: `*`
   * Month: `*`
   * Weekday: `*`
5. Click **Save**.

---

## Step 4: Trigger Your First Run

* **If your plan has SSH:** Run the exact command above once over SSH and watch the log finish in ~2 minutes.
* **If your plan has no SSH:** Temporarily set the Cron Job time to 2 minutes from now (or click the **Run** button if shown in hPanel), wait ~3 minutes, then check `cron.log` in `/home/u123456789/iptv-epg/` and change the schedule back to `0 4,16 * * *`.

---

## Step 5: Add Your Domain URL to Your IPTV Player

Once the first run finishes, your live endpoints are:

* **Recommended — Compressed (`.xml.gz`):**
  `https://yourdomain.com/epg/guide.xml.gz`
* **Fallback — Uncompressed (`.xml`):**
  `https://yourdomain.com/epg/guide.xml`
* **Live Status Dashboard:**
  `https://yourdomain.com/epg/`

## Reliability Built In
* **Atomic swaps:** Files are written to `.tmp`, XML-validated, and atomically renamed into place—players never receive a half-written file.
* **Per-source fallback cache:** Each feed (`ca`, `us`, `uk`) is cached independently in `iptv-epg/cache/`. If one source goes down, the last good copy is reused automatically.
* **Overlap protection:** Uses a lockfile (`build.lock`) so overlapping cron runs exit safely.
* **CLI-only guard:** `build_epg.php` refuses HTTP execution (`403 Forbidden`) even if accidentally placed in `public_html`.
