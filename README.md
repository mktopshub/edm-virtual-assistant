# CRM (Version 1.0), PHP edition

A team tool for email production. It slices an approved design into email-ready pieces, compresses
them, builds the email HTML, checks subject lines and email content before sending, keeps project and
change records, and prepares blocked-domain notices.

This edition is the PHP version of the Python application. The interface is unchanged.

## What changed from the Python version

| Python | PHP |
|---|---|
| Flask routes (`app.py`) | `routes.php` and `src/Lib/Router.php` (no framework to install) |
| Pillow (images) and a PSD reader | Imagick (reads PSD files) and `src/Imaging/Psd.php` (guide lines) |
| Background threads and in-memory job status | Background worker (`bin/worker.php`) and `jobs/<id>/job.json` |
| Playwright in Python (`optimizilla.py`) | Playwright in Node (`bin/compress.mjs`), started by PHP |
| `requests` (Imgur, Claude) | cURL (`src/Services/`) |
| Jinja templates | `templates/index.php` (plain PHP) |
| JSON data files | Same files and format (`data/*.json`), so existing records can be copied across |

The one component that is not PHP is the browser helper for compression. PHP has no mature library that
drives a headless browser for this site, so the helper is a small Node.js script (`bin/compress.mjs`).
If IT prefers zero Node.js, see "Decisions for IT" below.

## Requirements

- PHP 8.3 with the extensions `gd`, `curl`, `xml`, `mbstring`, `zip`, `dom`, `json`, and `imagick`
- ImageMagick (the Imagick extension needs it)
- Apache with `mod_rewrite` (or PHP's built-in server for testing)
- Node.js 18 or newer, for the compression helper only

No Composer packages are required.

## Set up

```bash
cd bin && npm install && npx playwright install chromium && cd ..
mkdir -p data jobs && chmod 775 data jobs        # must be writable by the web server
php tests/unit.php                                # 14 checks, no browser or internet needed
```

### Test on your machine

```bash
php -d upload_max_filesize=200M -d post_max_size=210M -S 127.0.0.1:5000 -t public public/index.php
```

Open http://127.0.0.1:5000.

### Run on Apache

Point the site's document root at `public/`. `public/.htaccess` sends every request that is not a real
file to `index.php`. Use `deploy/php.ini` for the upload limits, and `deploy/apache-site.conf` as a
starting point for the virtual host.

### Run in Docker

```bash
docker build -t crm-platform .
docker run -p 8080:80 \
  -e IMGUR_CLIENT_ID=... -e ANTHROPIC_API_KEY=... \
  -v crm-data:/var/www/crm/data -v crm-jobs:/var/www/crm/jobs \
  crm-platform
```

## Environment variables

| Variable | Required | Purpose |
|---|---|---|
| `IMGUR_CLIENT_ID` | Only for Imgur upload | Imgur API client ID |
| `ANTHROPIC_API_KEY` | Only for candidate generation | Claude API key, kept on the server |
| `PHP_CLI` | No (default `php`) | PHP command used to start the background worker |
| `CHROME_PATH` | No | Path to a Chromium binary, if Playwright's own download is not used |
| `APP_TIMEZONE` | No (default `Asia/Kuala_Lumpur`) | Time zone for dates in the records |

## Project structure

```
public/index.php         Front controller (every request goes through here)
public/.htaccess         Apache rules
public/static/app.js    The interface behaviour (unchanged from the Python version)
routes.php               Route table: every endpoint and its feature switch
bootstrap.php            Class loading and time zone
templates/index.php      The interface markup
src/Lib/                 Router, storage with file locks, HTTP helpers, errors
src/Domain/              Settings, change log, projects, usage records, subject lines and gate, QA, notices
src/Imaging/             Cut rows, PSD guide reader, slicing and thumbnails (Imagick), email HTML
src/Services/            cURL client, Imgur, Claude API, compression bridge
src/Pipeline/            Run records (jobs), the worker that runs the four stages
bin/worker.php           Background worker, started for each run
bin/compress.mjs         Browser helper for imagecompressor.com (Node.js and Playwright)
tests/unit.php           Checks that need no server or internet
deploy/                  Apache site, PHP settings
data/                    Records (created at first use; not in Git)
jobs/                    Run folders (created at first use; not in Git)
```

## Decisions for IT

1. **Browser helper (Node.js).** The compression step drives imagecompressor.com in a headless browser.
   Options: (a) keep `bin/compress.mjs` (recommended; about 90 lines, one dependency); (b) replace it with a
   PHP headless-browser library your IT approves; (c) turn compression off in Settings and use the
   site's manual save for each slice.
2. **Background runs use `exec`.** A run starts `php bin/worker.php <id>` in the background. Shared hosts
   often disable `exec`. On Linux servers this works as set up in the Dockerfile.
3. **Sign-in is not built yet.** Keep the host on the company network, or put it behind company sign-in,
   before the team uses it.

## Data compatibility

The JSON files in `data/` have the same structure as the Python version. To move existing records, copy
`data/*.json` from the Python project into this project's `data/` folder before the first start.

## Testing

- `php tests/unit.php`: 14 checks (cut rows, PSD guides, subject rules, Omnisend gate, QA rules).
- Checked in this build with the PHP server and a headless browser: 48 of 50 API checks; a full offline
  pipeline run from a PSD with guides to the email HTML; the interface tabs, PSD preview, QA, notice flow,
  and change log, with no script errors.
- Not checked here (no internet access from the build environment): live compression on
  imagecompressor.com, Imgur upload, the Claude API, and the Docker image build.

## Known limits

- Job status is kept in each run's `job.json`. Old run folders are not cleaned up automatically.
- Records are JSON files with file locks. This is fine for a small team; a database is the next step if
  the team grows.
- The compression step depends on the imagecompressor.com page. If the page changes, update the selectors
  in `src/Services/Compressor.php` and `bin/compress.mjs`.
- Only horizontal PSD guides are used as cut rows, and only the flattened image is sliced.
