#!/usr/bin/env bash
#
# Cut a release: bump the version everywhere, commit, tag and publish.
#
# Usage: ./bin/release.sh <version> ["release notes"]
#        ./bin/release.sh <version> --notes-file <path>
#
# Multi-line notes are best passed via --notes-file; a single argument is
# collapsed into one changelog line.
#
# Version rules:
#   x.x.N  bug fixes and small changes
#   x.N.0  new features, backwards compatible
#   N.0.0  breaking changes

set -euo pipefail

VERSION="${1:-}"
shift || true

NOTES=""
CHANGELOG_MD=""

while [[ $# -gt 0 ]]; do
	case "$1" in
	--notes-file)
		CHANGELOG_MD="${2:-}"
		if [[ ! -f "$CHANGELOG_MD" ]]; then
			echo "Notes file not found: $CHANGELOG_MD" >&2
			exit 1
		fi
		NOTES=$(cat "$CHANGELOG_MD")
		shift 2
		;;
	*)
		NOTES="$1"
		shift
		;;
	esac
done

PLUGIN_FILE="giftcard-credit.php"
README_TXT="readme.txt"

if [[ -z "$VERSION" ]]; then
	echo "Usage: $0 <version> [\"release notes\"] | --notes-file <path>" >&2
	exit 1
fi

if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	echo "Version must look like x.y.z, got: $VERSION" >&2
	exit 1
fi

if [[ ! -f "$PLUGIN_FILE" ]]; then
	echo "Run this from the plugin root." >&2
	exit 1
fi

current=$(grep -m1 "^define( 'GCC_VERSION'" "$PLUGIN_FILE" | sed -E "s/.*'([^']+)'.*/\1/")
echo "Current version: $current"
echo "New version:     $VERSION"

if [[ "$current" == "$VERSION" ]]; then
	echo "Version is already $VERSION; nothing to bump." >&2
	exit 1
fi

# Refuse a downgrade.
if [[ "$(printf '%s\n%s\n' "$current" "$VERSION" | sort -V | head -n1)" != "$current" ]]; then
	echo "Refusing to move backwards from $current to $VERSION." >&2
	exit 1
fi

# 1. The GCC_VERSION constant.
sed -i.bak -E "s/GCC_VERSION', '[^']+'/GCC_VERSION', '${VERSION}'/" "$PLUGIN_FILE"

# 2. The plugin header docblock, preserving the " * Version:" alignment.
sed -i.bak -E "s/^( \* Version:[[:space:]]+).*/\1${VERSION}/" "$PLUGIN_FILE"

# 3. The WP.org readme stable tag.
sed -i.bak -E "s/^(Stable tag:).*/\1 ${VERSION}/" "$README_TXT"

rm -f "$PLUGIN_FILE.bak" "$README_TXT.bak"

# 4. Prepend a changelog entry to readme.txt. The heading is inserted just
# above the previous entry so the changelog stays newest-first.
if [[ -n "$CHANGELOG_MD" && -f "$CHANGELOG_MD" ]]; then
	ENTRY=$(printf '= %s =\n%s\n\n' "$VERSION" "$NOTES")
	TMP_README=$(mktemp)
	awk -v entry="$ENTRY" '
		/^== Changelog ==/ { print; print ""; printf "%s", entry; skip = 1 }
		skip && /^= [0-9]/ { print ""; skip = 0 }
		skip { next }
		{ print }
	' "$README_TXT" > "$TMP_README"
	mv "$TMP_README" "$README_TXT"
	rm -f "$CHANGELOG_MD"
fi

# Fail loudly rather than shipping a half-bumped release.
found=$(grep -c "$VERSION" "$PLUGIN_FILE")
if [[ "$found" -lt 2 ]]; then
	echo "Version bump did not apply to both header and constant in $PLUGIN_FILE." >&2
	exit 1
fi

echo
echo "Versions now read:"
grep -nE "^Version:|GCC_VERSION|^Stable tag:" "$PLUGIN_FILE" "$README_TXT" | sed 's/^/  /'

if [[ -z "$NOTES" ]]; then
	NOTES="Release ${VERSION}."
fi

git add -A
git commit -m "Release v${VERSION}" -m "$NOTES"

git tag -a "v${VERSION}" -m "v${VERSION}"

echo
echo "Committed and tagged v${VERSION}."

if git remote get-url origin >/dev/null 2>&1; then
	git push origin HEAD
	git push origin "v${VERSION}"

	if command -v gh >/dev/null 2>&1; then
		gh release create "v${VERSION}" --title "v${VERSION}" --notes "$NOTES"
		echo "Published GitHub release v${VERSION}."
	else
		echo "gh not found; tag pushed but no GitHub release was created." >&2
	fi
else
	echo "No 'origin' remote configured; commit and tag are local only." >&2
fi