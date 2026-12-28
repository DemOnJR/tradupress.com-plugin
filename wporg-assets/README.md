# WordPress.org directory assets

These files go to the plugin's SVN `/assets` folder (top level, not `trunk/assets`). They are not part of the plugin zip: `bin/build-zip.py` only packs `tradupress/`.

| File | What it is |
|---|---|
| `icon-128x128.png`, `icon-256x256.png` | Brand-blue speech bubble with "T" (Tradu) in Bricolage Grotesque ExtraBold. |
| `banner-772x250.png`, `banner-1544x500.png` | "Tradu" wordmark, "Say [Bonjour] to every visitor" and the greeting in five languages. |
| `screenshot-1.png` … `screenshot-6.png` | 1280×800 captures of a site running the release zip installed as `tradu`, in the order of readme.txt's `== Screenshots ==`. |

`src/` holds the HTML the icon and banners are rendered from, and `render.js` (Playwright + Chromium): edit the HTML, then render at the exact sizes and check them at real size.

After uploading to SVN, set the MIME type: `svn propset svn:mime-type image/png assets/*.png`.
