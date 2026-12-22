#!/usr/bin/env bash
# Pre-commit / pre-release security audit for an INSPIRE WordPress project.
# Usage: bash audit.sh [project-root]     (default: current directory)
# Exit codes: 0 = all clear, 1 = warnings to review, 2 = high-severity issues.

set -u
ROOT="${1:-.}"
cd "$ROOT" || { echo "Cannot open $ROOT"; exit 2; }
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

worst=0
bump() { [ "$1" -gt "$worst" ] && worst="$1"; return 0; }
section() { [ "${AUDIT_QUIET:-0}" = 1 ] || printf '\n== %s ==\n' "$1"; }
QUIET="${AUDIT_QUIET:-0}"
ok()   { [ "$QUIET" = 1 ] || printf '  ok    %s\n' "$1"; }
warn() { printf '  WARN  %s\n' "$1"; bump 1; }
bad()  { printf '  HIGH  %s\n' "$1"; bump 2; }
skip() { printf '  skip  %s\n' "$1"; bump 1; }

in_git=0
git rev-parse --is-inside-work-tree >/dev/null 2>&1 && in_git=1
tracked() { [ "$in_git" = 1 ] && git ls-files --error-unmatch "$1" >/dev/null 2>&1; }

# Paths in .secure-build-ignore (bundled third-party code) are skipped everywhere.
IGNORES=""
[ -f .secure-build-ignore ] && IGNORES="$(grep -vE '^[[:space:]]*(#|$)' .secure-build-ignore | sed -e 's#^\./##' -e 's#/*$##')"
ignored() {
  local p="${1#./}" i
  [ -z "$IGNORES" ] && return 1
  while IFS= read -r i; do
    [ -z "$i" ] && continue
    case "$p" in "$i"|"$i"/*) return 0 ;; esac
  done <<< "$IGNORES"
  return 1
}

find_manifests() {
  find . -name "$1" -not -path '*/node_modules/*' -not -path '*/vendor/*' \
       -not -path '*/.git/*' -not -path '*/dist/*' -not -path '*/build/*' 2>/dev/null |
  while IFS= read -r f; do ignored "$f" || printf '%s\n' "$f"; done
}

[ "${AUDIT_QUIET:-0}" = 1 ] || echo "Security audit: $(pwd)"

# ---------------------------------------------------------------- npm
section "npm"
npm_found=0
while IFS= read -r pkg; do
  [ -z "$pkg" ] && continue
  npm_found=1
  dir="$(dirname "$pkg")"
  if [ -f "$dir/package-lock.json" ]; then
    lock="$dir/package-lock.json"
  elif [ -f "$dir/pnpm-lock.yaml" ]; then
    lock="$dir/pnpm-lock.yaml"
  elif [ -f "$dir/yarn.lock" ]; then
    lock="$dir/yarn.lock"
  else
    lock=""
  fi
  if [ -z "$lock" ]; then
    bad "$dir: no lockfile. Run npm install once, commit package-lock.json, then use npm ci."
    continue
  fi
  if [ "$in_git" = 1 ] && ! tracked "$lock"; then
    warn "$lock exists but is not committed."
  else
    ok "$lock present"
  fi
  if [ "${lock##*/}" = "package-lock.json" ] && command -v npm >/dev/null 2>&1; then
    out="$(cd "$dir" && npm audit --omit=dev --audit-level=high 2>&1)"; code=$?
    if [ $code -eq 0 ]; then
      ok "$dir: npm audit (production deps) found no high/critical issues"
    else
      if echo "$out" | grep -qiE 'ENOTFOUND|ECONNREFUSED|ETIMEDOUT|network|403'; then
        skip "$dir: npm audit could not reach the registry"
      else
        bad "$dir: npm audit found high/critical issues in production dependencies"
        echo "$out" | tail -n 25 | sed 's/^/        /'
      fi
    fi
    prod_code=$code
    out="$(cd "$dir" && npm audit --audit-level=high 2>&1)"; code=$?
    if [ $prod_code -eq 0 ] && [ $code -ne 0 ] && ! echo "$out" | grep -qiE 'ENOTFOUND|ECONNREFUSED|ETIMEDOUT|network'; then
      warn "$dir: high/critical issues in dev dependencies (build tooling). Run npm audit for detail."
    fi
  elif ! command -v npm >/dev/null 2>&1; then
    skip "$dir: npm not installed, audit not run"
  else
    skip "$dir: $lock found; run pnpm audit / yarn npm audit by hand"
  fi
  if grep -qE '"(preinstall|install|postinstall)"' "$pkg"; then
    warn "$pkg defines install scripts. Check they're expected."
  fi
done < <(find_manifests package.json)
[ $npm_found = 0 ] && [ "$QUIET" != 1 ] && echo "  (no package.json found)"

# ---------------------------------------------------------------- Composer
section "Composer"
comp_found=0
while IFS= read -r cj; do
  [ -z "$cj" ] && continue
  comp_found=1
  dir="$(dirname "$cj")"
  if ! grep -qE '"require(-dev)?"[[:space:]]*:[[:space:]]*\{[^}]*"[a-z0-9_.-]+/[a-z0-9_.-]+"' <(tr -d '\n' < "$cj"); then
    ok "$cj requires only PHP or PHP extensions, so there are no packages to lock or audit"
    continue
  fi
  if [ ! -f "$dir/composer.lock" ]; then
    bad "$dir: no composer.lock. Commit it so every install is identical."
    continue
  fi
  if [ "$in_git" = 1 ] && ! tracked "$dir/composer.lock"; then
    warn "$dir/composer.lock exists but is not committed."
  else
    ok "$dir/composer.lock present"
  fi
  if command -v composer >/dev/null 2>&1; then
    out="$(cd "$dir" && composer audit --locked --no-interaction --format=plain 2>&1)"; code=$?
    if [ $code -eq 0 ]; then
      ok "$dir: composer audit found no advisories"
    elif echo "$out" | grep -qiE 'could not|failed to|curl error|network'; then
      skip "$dir: composer audit could not reach Packagist"
    else
      bad "$dir: composer audit found security advisories"
      echo "$out" | tail -n 25 | sed 's/^/        /'
    fi
  else
    skip "$dir: composer not installed, audit not run"
  fi
  if ! grep -q '"allow-plugins"' "$cj"; then
    warn "$cj has no config.allow-plugins list. Composer plugins run code on install, so list them explicitly."
  fi
done < <(find_manifests composer.json)
[ $comp_found = 0 ] && [ "$QUIET" != 1 ] && echo "  (no composer.json found)"

# ---------------------------------------------------------------- Secrets and repo hygiene
section "Secrets and repository"
if [ "$in_git" = 1 ]; then
  risky="$(git ls-files | grep -E '(^|/)(\.env(\..*)?|wp-config\.php|auth\.json|.*\.(pem|key|p12|pfx|sql|sql\.gz)|id_rsa.*|\.htpasswd)$' | grep -vE '\.env\.(example|sample|dist)$')"
  if [ -n "$risky" ]; then
    bad "Sensitive-looking files are committed:"
    echo "$risky" | sed 's/^/        /'
  else
    ok "No .env, wp-config.php, keys or database dumps committed"
  fi
  for d in node_modules .env; do
    if [ -f .gitignore ] && grep -qE "^/?${d//./\\.}/?$" .gitignore; then :; else
      warn ".gitignore does not list $d"
    fi
  done
  secrets="$(git grep -nIE '(AKIA[0-9A-Z]{16}|sk_live_[0-9a-zA-Z]{20,}|rk_live_[0-9a-zA-Z]{20,}|ghp_[0-9A-Za-z]{36}|github_pat_[0-9A-Za-z_]{40,}|xox[baprs]-[0-9A-Za-z-]{10,}|-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|SG\.[0-9A-Za-z_-]{22}\.[0-9A-Za-z_-]{43})' -- ':!*.lock' ':!*lock.json' ':!*.min.js' 2>/dev/null | head -20)"
  if [ -n "$secrets" ]; then
    bad "Possible secrets in tracked files (rotate them, then remove from history):"
    echo "$secrets" | cut -c1-160 | sed 's/^/        /'
  else
    ok "No obvious API keys or private keys in tracked files"
  fi
  gkeys="$(git grep -nIE 'AIza[0-9A-Za-z_-]{35}' -- ':!*.min.js' 2>/dev/null | head -5)"
  [ -n "$gkeys" ] && warn "Google API key(s) in code. Fine for Maps on the front end only if restricted by HTTP referrer in Google Cloud." && echo "$gkeys" | cut -c1-160 | sed 's/^/        /'
else
  skip "Not a git repository, so committed-file checks were skipped"
fi

# ---------------------------------------------------------------- WordPress code
section "WordPress PHP scan"
if command -v python3 >/dev/null 2>&1; then
  if [ "$QUIET" = 1 ]; then
    scan_out="$(python3 "$SCRIPT_DIR/wp_scan.py" --min-severity MEDIUM .)"; code=$?
  else
    scan_out="$(python3 "$SCRIPT_DIR/wp_scan.py" .)"; code=$?
  fi
  if [ "$QUIET" != 1 ] || [ "$code" -ne 0 ]; then
    [ "$QUIET" = 1 ] && printf '\n== WordPress PHP scan ==\n'
    echo "$scan_out" | sed 's/^/  /'
  fi
  bump "$code"
else
  skip "python3 not installed, PHP scan not run"
fi

if [ -n "$(find . -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -print -quit)" ]; then
  if [ -x vendor/bin/phpcs ] && [ -d vendor/wp-coding-standards ]; then
    section "PHPCS (WordPress security sniffs)"
    vendor/bin/phpcs --standard=WordPress-Extra --sniffs=WordPress.Security.EscapeOutput,WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput,WordPress.DB.PreparedSQL \
      --extensions=php --ignore=vendor/*,node_modules/* -q . | tail -n 40 | sed 's/^/  /'
    [ "${PIPESTATUS[0]}" -ne 0 ] && warn "PHPCS reported security sniffs (see above)"
  fi
fi

# ---------------------------------------------------------------- Summary
printf '\n'
case $worst in
  0) echo "  Result: Ready. Nothing needs attention." ;;
  1) echo "  Result: Needs attention. Review the warnings above." ;;
  *) echo "  Result: Blocked. Fix the HIGH items before release." ;;
esac
exit $worst
