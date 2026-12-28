#!/usr/bin/env bash
# Send a release zip to the plugin's SVN repository on WordPress.org: trunk, tags/<version> and the page's images,
# in one commit. A version that is already there is left alone.
#   SVN_USERNAME=... SVN_PASSWORD=... bin/deploy-wporg.sh dist/tradu-1.2.3.zip 1.2.3
# SVN_URL: another repository (bin/test-deploy.sh uses a local one).
set -euo pipefail
zip="$(realpath "$1")"; version="$2"
url="${SVN_URL:-https://plugins.svn.wordpress.org/tradu}"
images="$(cd "$(dirname "$0")/../wporg-assets" && pwd)"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT

svn checkout -q --non-interactive --depth immediates "$url" "$work/svn"
cd "$work/svn"
svn update -q --non-interactive --set-depth immediates tags
if [ -e "tags/$version" ]; then echo "$version is already on WordPress.org: nothing to do"; exit 0; fi
svn update -q --non-interactive --set-depth infinity trunk assets

unzip -q "$zip" -d "$work/zip"
grep -qE "^Stable tag:[[:space:]]*${version//./\\.}[[:space:]]*$" "$work/zip/tradu/readme.txt" || { echo "the zip is not version $version" >&2; exit 1; }
rsync -rc --delete --exclude=.svn "$work/zip/tradu/" trunk/
rsync -rc --delete --exclude=.svn --include='*.png' --include='*.jpg' --include='*.gif' --include='*.svg' --exclude='*' "$images/" assets/

svn add -q --force --no-ignore trunk assets
svn status trunk assets | sed -n 's/^!.\{7\}//p' | while IFS= read -r gone; do svn delete -q "$gone@"; done
# Without its type, WordPress.org offers an image as a download.
find assets -name '*.png' -exec svn propset -q svn:mime-type image/png {} +
svn copy -q trunk "tags/$version"

echo "Changes: $(svn status | cut -c1 | sort | uniq -c | tr -s ' \n' ' ')"
login=(); [ -z "${SVN_USERNAME:-}" ] || login=(--username "$SVN_USERNAME" --password-from-stdin)
printf '%s' "${SVN_PASSWORD:-}" | svn commit --non-interactive --no-auth-cache "${login[@]}" -m "Release $version"
