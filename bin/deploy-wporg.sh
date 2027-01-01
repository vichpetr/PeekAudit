#!/usr/bin/env bash
# Publishes dist/wporg (made by bin/build-release.sh) and the images in .wordpress-org/ to the WordPress.org
# directory: trunk, tags/<version> and assets in one commit.
#
# Usage: SVN_USERNAME=... SVN_PASSWORD=... bin/deploy-wporg.sh <version>
#   SVN_URL overrides the repository, for a test against a local one.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"

VERSION="${1:?version}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Bad version '$VERSION'" >&2; exit 1; }
URL="${SVN_URL:-https://plugins.svn.wordpress.org/peekaudit}"

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

unzip -q dist/wporg/peekaudit.zip -d "$WORK/build"
grep -qx "Stable tag: $VERSION" "$WORK/build/peekaudit/readme.txt" || { echo "The package is not version $VERSION" >&2; exit 1; }

svn checkout -q --depth immediates "$URL" "$WORK/svn"
svn update -q --set-depth immediates "$WORK/svn/tags"
svn update -q --set-depth infinity "$WORK/svn/trunk" "$WORK/svn/assets"
if [ -e "$WORK/svn/tags/$VERSION" ]; then
	echo "Version $VERSION is already published."
	exit 0
fi

rsync -rc --delete --exclude=.svn "$WORK/build/peekaudit/" "$WORK/svn/trunk/"
rsync -rc --delete --exclude=.svn .wordpress-org/ "$WORK/svn/assets/"

cd "$WORK/svn"
svn add -q --force trunk assets
svn status trunk assets | sed -n 's/^! *//p' | while IFS= read -r path; do svn rm -q "$path"; done
svn propset -q svn:mime-type image/png assets/*.png
svn propset -q svn:mime-type image/svg+xml assets/*.svg
svn copy -q trunk "tags/$VERSION"
svn status
printf '%s' "${SVN_PASSWORD:?}" | svn commit -m "Release $VERSION" --username "${SVN_USERNAME:?}" --password-from-stdin --no-auth-cache --non-interactive
