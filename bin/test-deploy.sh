#!/usr/bin/env bash
# Try bin/deploy-wporg.sh on a throw-away local SVN repository. Needs subversion, rsync and unzip.
set -euo pipefail
cd "$(dirname "$0")/.."
version="$(sed -n 's/^Stable tag:[[:space:]]*//p' tradupress/readme.txt | tr -d '\r')"
python3 -I bin/build-zip.py
t="$(mktemp -d)"; trap 'rm -rf "$t"' EXIT
svnadmin create "$t/repo"; export SVN_URL="file://$t/repo"
# An earlier release, with a file the new one no longer has (and an @ in its name, which SVN reads as a revision).
mkdir -p "$t/seed/trunk/old" "$t/seed/tags/0.0.1" "$t/seed/assets"
echo old | tee "$t/seed/trunk/old/gone@2x.php" "$t/seed/tags/0.0.1/tradu.php" "$t/seed/assets/screenshot-99.png" >/dev/null
svn import -q "$t/seed" "$SVN_URL" -m seed

bash bin/deploy-wporg.sh "dist/tradu-$version.zip" "$version"
svn export -q "$SVN_URL" "$t/out"; unzip -q "dist/tradu-$version.zip" -d "$t/zip"
diff -r "$t/zip/tradu" "$t/out/trunk"
diff -r "$t/zip/tradu" "$t/out/tags/$version"
test -f "$t/out/tags/0.0.1/tradu.php"
diff <(cd wporg-assets && ls ./*.png) <(cd "$t/out/assets" && ls ./*)
test "$(svn propget svn:mime-type "$SVN_URL/assets/icon-128x128.png")" = image/png
before="$(svnlook youngest "$t/repo")"
bash bin/deploy-wporg.sh "dist/tradu-$version.zip" "$version"
test "$(svnlook youngest "$t/repo")" = "$before"
if bash bin/deploy-wporg.sh "dist/tradu-$version.zip" 9.9.9 2>/dev/null; then echo "a wrong version was accepted"; exit 1; fi
echo "deploy test passed"
