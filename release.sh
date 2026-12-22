#!/usr/bin/env bash
#
# Publish a GitHub release of INSPIRE Contact Form.
#
#   ./release.sh            check everything, build the zip, ask, then publish
#   ./release.sh --dry-run  check everything and build the zip, publish nothing
#
# Before running: bump the Version header, ICF_VERSION and the readme's
# Stable tag, add a changelog entry, then commit and push to main.
#
# Needs the GitHub CLI, signed in once:  brew install gh && gh auth login
# Works with the bash that ships with macOS (3.2).

set -euo pipefail

PLUGIN_SLUG="inspire-contact-form"
MAIN_FILE="inspire-contact-form.php"
README="readme.txt"
BRANCH="main"

DRY_RUN=0
for arg in "$@"; do
	case "$arg" in
		--dry-run) DRY_RUN=1 ;;
		-h|--help) sed -n '2,13p' "$0"; exit 0 ;;
		*) echo "Unknown option: $arg (try --help)"; exit 1 ;;
	esac
done

fail() { echo; echo "  ✗ $1"; echo; exit 1; }
ok()   { echo "  ✓ $1"; }

# Always run from the repo root (the folder this script lives in).
cd "$(dirname "$0")"
[ -f "$MAIN_FILE" ] || fail "Can't find $MAIN_FILE. Run this from the inspire-contact-form repo."

echo
echo "INSPIRE Contact Form release"
echo

# ---------- version numbers ----------

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*//p' "$MAIN_FILE" | head -1 | tr -d '[:space:]')"
[ -n "$VERSION" ] || fail "No Version: header found in $MAIN_FILE."
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail "Version \"$VERSION\" isn't in the form 1.2.3."
TAG="v$VERSION"

CONST="$(sed -n "s/^define( 'ICF_VERSION', '\([^']*\)' );/\1/p" "$MAIN_FILE" | head -1)"
[ "$CONST" = "$VERSION" ] || fail "ICF_VERSION is \"$CONST\" but the Version header is \"$VERSION\". Make them match."

STABLE="$(sed -n 's/^Stable tag:[[:space:]]*//p' "$README" | head -1 | tr -d '[:space:]')"
[ "$STABLE" = "$VERSION" ] || fail "The readme's Stable tag is \"$STABLE\" but the plugin is \"$VERSION\". Make them match."

NOTES="$(awk -v v="$VERSION" '
	$0 == "= " v " =" { found = 1; next }
	found && (/^= .* =$/ || /^== /) { exit }
	found && NF { print }
' "$README")"
[ -n "$NOTES" ] || fail "No changelog entry for $VERSION in $README. Add a \"= $VERSION =\" section."

ok "Version $VERSION (header, ICF_VERSION and readme agree, changelog entry found)"

# The repo to release to comes from the plugin's own update setting,
# so releases always go where sites look for them.
REPO="$(sed -n "s#.*'ICF_UPDATE_REPO', 'https://github.com/\([^/']*/[^/']*\)/*'.*#\1#p" "$MAIN_FILE" | head -1)"
[ -n "$REPO" ] || fail "Couldn't read the GitHub repo from ICF_UPDATE_REPO in $MAIN_FILE."
ok "Releasing to github.com/$REPO"

# ---------- git state ----------

CURRENT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
[ "$CURRENT_BRANCH" = "$BRANCH" ] || fail "You're on \"$CURRENT_BRANCH\". Switch to $BRANCH first."

[ -z "$(git status --porcelain)" ] || fail "You have uncommitted changes. Commit and push them first:
$(git status --short | sed 's/^/      /')"

git fetch --quiet origin "$BRANCH" --tags || fail "Couldn't reach GitHub to check $BRANCH."
LOCAL="$(git rev-parse HEAD)"
REMOTE="$(git rev-parse "origin/$BRANCH")"
if [ "$LOCAL" != "$REMOTE" ]; then
	if git merge-base --is-ancestor "$REMOTE" "$LOCAL"; then
		fail "You have commits that aren't on GitHub yet. Run: git push origin $BRANCH"
	else
		fail "GitHub's $BRANCH has commits you don't have. Run: git pull origin $BRANCH"
	fi
fi
ok "On $BRANCH, nothing uncommitted, in step with GitHub ($(git rev-parse --short HEAD))"

# Compare version numbers, not exact tag names, so a hand-made tag such as
# "v.1.1.1" or "1.1.1" still counts as version 1.1.1 being released.
EXISTING="$( { git tag -l; git ls-remote --tags origin | sed 's#.*refs/tags/##; s/\^{}$//'; } \
	| sed -n 's/^[vV]\{0,1\}\.\{0,1\}\([0-9][0-9.]*\)$/\1/p' | grep -Fx "$VERSION" || true)"
[ -z "$EXISTING" ] || fail "Version $VERSION has already been released. Bump the version for a new release."
ok "Version $VERSION hasn't been released yet (tag will be $TAG)"

# ---------- build the zip ----------

BUILD_DIR="$(mktemp -d)"
trap 'rm -rf "$BUILD_DIR"' EXIT
ZIP_NAME="$PLUGIN_SLUG-$VERSION.zip"
ZIP="$BUILD_DIR/$ZIP_NAME"

git archive --format=zip --prefix="$PLUGIN_SLUG/" -o "$ZIP" HEAD

ZIP_VERSION="$(unzip -p "$ZIP" "$PLUGIN_SLUG/$MAIN_FILE" | sed -n 's/^ \* Version:[[:space:]]*//p' | head -1 | tr -d '[:space:]')"
[ "$ZIP_VERSION" = "$VERSION" ] || fail "The built zip doesn't contain version $VERSION. Something is wrong with the build."
LISTING="$(unzip -l "$ZIP")"
grep -q "$PLUGIN_SLUG/lib/plugin-update-checker/plugin-update-checker.php" <<< "$LISTING" \
	|| fail "The built zip is missing the update checker library."
if grep -Eq "$PLUGIN_SLUG/(release\.sh|\.git|Claude outputs|tools/|lib/plugin-update-checker/build/)" <<< "$LISTING"; then
	fail "The built zip contains files that shouldn't ship. Check .gitattributes."
fi
FILE_COUNT="$(tail -1 <<< "$LISTING" | awk '{print $2}')"
ok "Built $ZIP_NAME ($FILE_COUNT files, unpacks to $PLUGIN_SLUG/)"

echo
echo "  Release notes:"
while IFS= read -r line; do echo "    $line"; done <<< "$NOTES"
echo

if [ "$DRY_RUN" -eq 1 ]; then
	mkdir -p "Claude outputs"
	cp "$ZIP" "Claude outputs/$ZIP_NAME"
	echo "Dry run: nothing published. The zip is in \"Claude outputs/$ZIP_NAME\" if you want to test it."
	echo
	exit 0
fi

# ---------- publish ----------

command -v gh >/dev/null 2>&1 || fail "The GitHub CLI isn't installed. Run: brew install gh && gh auth login"
gh auth status >/dev/null 2>&1 || fail "The GitHub CLI isn't signed in. Run: gh auth login"

printf "Publish %s to github.com/%s? Sites will be offered this update. [y/N] " "$TAG" "$REPO"
read -r ANSWER
case "$ANSWER" in
	y|Y|yes|YES) ;;
	*) echo; echo "Cancelled. Nothing was published."; echo; exit 0 ;;
esac

NOTES_FILE="$BUILD_DIR/notes.md"
printf '%s\n' "$NOTES" > "$NOTES_FILE"

URL="$(gh release create "$TAG" "$ZIP" \
	--repo "$REPO" \
	--target "$LOCAL" \
	--title "$VERSION" \
	--notes-file "$NOTES_FILE")"

echo
ok "Published $TAG"
echo "    $URL"
echo
echo "Sites pick this up within about 12 hours, or straight away with"
echo "\"Check for updates\" on the Plugins screen."
echo
