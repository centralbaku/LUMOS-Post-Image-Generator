#!/usr/bin/env bash
# Publish a new version:  scripts/release.sh 1.2.0 "What changed"
# Bumps the version, commits, tags and pushes. GitHub Actions builds the zip and
# every WordPress site with the plugin shows "Update available" (checks every 6 hours,
# or immediately via Dashboard → Updates → Check again).
set -euo pipefail
cd "$(dirname "$0")/.."
V="${1:?usage: scripts/release.sh X.Y.Z \"notes\"}"; NOTES="${2:-Release $V}"
[[ "$V" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version must look like 1.2.0"; exit 1; }
git diff --quiet HEAD -- . ':!lumos-post-cover.php' ':!CHANGELOG.md' 2>/dev/null || { echo "Commit your changes first."; exit 1; }
for f in *.php; do php -l "$f" >/dev/null; done
sed -i.bak -E "s/^( \* Version:[[:space:]]+).*/\1$V/" lumos-post-cover.php
sed -i.bak -E "s/define\( 'LPC_VERSION', '[^']+' \)/define( 'LPC_VERSION', '$V' )/" lumos-post-cover.php
rm -f lumos-post-cover.php.bak
{ printf "## %s — %s\n- %s\n\n" "$V" "$(date +%Y-%m-%d)" "$NOTES"; cat CHANGELOG.md; } > CHANGELOG.tmp && mv CHANGELOG.tmp CHANGELOG.md
git add lumos-post-cover.php CHANGELOG.md
git commit -m "Release v$V: $NOTES"
git tag "v$V"
git push origin main "v$V"
echo "Pushed v$V. GitHub is building the release: https://github.com/centralbaku/LUMOS-Post-Image-Generator/actions"
