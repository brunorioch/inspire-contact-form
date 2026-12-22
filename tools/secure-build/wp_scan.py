#!/usr/bin/env python3
"""Quick pattern scan of WordPress PHP for common security mistakes.

Usage:
    python3 wp_scan.py [--min-severity LOW|MEDIUM|HIGH] [path ...]   (default: current directory)

Paths listed in a .secure-build-ignore file at the repo root (one per line) are
skipped, for bundled third-party code such as lib/plugin-update-checker/.

This is a tripwire, not a proof. It flags lines for a person to read.
To accept a finding after reviewing it, add a comment on that line:
    // secure-build: ok <reason>
Exit codes: 0 = no findings, 1 = medium/low findings only, 2 = at least one high.
"""
import os
import re
import sys

SKIP_DIRS = {".git", "node_modules", "vendor", "dist", "build", ".cache", "wp-admin",
             "wp-includes", "languages", "tests", "test"}
SUPERGLOBAL = r"\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\b"
ESCAPERS = re.compile(
    r"\b(esc_html|esc_attr|esc_url|esc_textarea|esc_js|esc_xml|wp_kses\w*|absint|intval|"
    r"floatval|wp_json_encode|json_encode|number_format\w*|sanitize_\w+|"
    r"the_\w+|wc_price|selected|checked|disabled|get_avatar|wp_nonce_field|"
    r"paginate_links|get_the_post_thumbnail|wp_get_attachment_image|tag_escape)\s*\(|"
    r"\(\s*int\s*\)|\(\s*float\s*\)",
)
SANITISERS = re.compile(
    r"\b(sanitize_\w+|absint|intval|floatval|wp_unslash|isset|empty|array_key_exists|"
    r"wp_verify_nonce|check_admin_referer|check_ajax_referer|is_email|esc_\w+|"
    r"wp_kses\w*|filter_input|filter_var|in_array|is_numeric|wp_handle_upload|"
    r"media_handle_upload|rest_sanitize_\w+|count)\s*\(",
)
CLEANERS = re.compile(
    r"\b(sanitize_\w+|absint|intval|floatval|esc_\w+|wp_kses\w*|is_email|filter_var|"
    r"filter_input|in_array|rest_sanitize_\w+)\s*\(|\(\s*(int|float|bool)\s*\)"
)
SUPPRESS = re.compile(r"secure-build:\s*ok\b", re.I)
# A phpcs:ignore for a security sniff *with a written reason* ("-- why") is treated
# as a reviewed decision, the same convention WordPress Coding Standards use.
PHPCS_REVIEWED = re.compile(r"phpcs:ignore\s+WordPress\.(Security|DB)\.[\w.,\s]*--\s*\S", re.I)


class Finding:
    def __init__(self, path, line, sev, rule, msg, snippet):
        self.path, self.line, self.sev, self.rule, self.msg = path, line, sev, rule, msg
        self.snippet = snippet.strip()[:140]


def statement_from(lines, i, max_lines=6):
    """Join lines from i until the statement ends with ';' (or a PHP close tag)."""
    parts = []
    for j in range(i, min(i + max_lines, len(lines))):
        parts.append(lines[j])
        if ";" in lines[j] or "?>" in lines[j]:
            break
    return " ".join(parts)


def strip_comments(line):
    s = line.strip()
    if s.startswith(("//", "#", "*", "/*")):
        return ""
    return re.sub(r"(?<!:)//.*$", "", line)


def find_function_body(src, name):
    m = re.search(r"function\s+" + re.escape(name) + r"\s*\(", src)
    if not m:
        return None
    start = src.find("{", m.end())
    if start == -1:
        return None
    depth = 0
    for k in range(start, len(src)):
        if src[k] == "{":
            depth += 1
        elif src[k] == "}":
            depth -= 1
            if depth == 0:
                return src[start:k]
    return src[start:]


def scan_file(path):
    try:
        with open(path, encoding="utf-8", errors="replace") as fh:
            src = fh.read()
    except OSError:
        return []
    lines = src.splitlines()
    out = []

    def add(i, sev, rule, msg):
        if SUPPRESS.search(lines[i]) or PHPCS_REVIEWED.search(lines[i]):
            return
        if i > 0 and PHPCS_REVIEWED.search(lines[i - 1]) and lines[i - 1].strip().startswith("//"):
            return
        if rule == "unsanitised-input" and any(f.line == i + 1 and f.sev == "HIGH" for f in out):
            return  # already reported more specifically
        out.append(Finding(path, i + 1, sev, rule, msg, lines[i]))

    # Variables assigned straight from request data without sanitising ("tainted")
    tainted = set()
    for raw in lines:
        m = re.search(r"(\$\w+)\s*=\s*([^;=][^;]*)", strip_comments(raw))
        if m and re.search(SUPERGLOBAL, m.group(2)) and not CLEANERS.search(m.group(2)):
            tainted.add(m.group(1))
    tainted.discard("$this")

    def uses_tainted(text):
        return any(re.search(re.escape(v) + r"(?!\w)", text) for v in tainted)

    for i, raw in enumerate(lines):
        line = strip_comments(raw)
        if not line.strip():
            continue

        # Output of raw request data
        if re.search(r"(\becho\b|\bprint\b|<\?=)", line):
            stmt = statement_from(lines, i)
            if re.search(SUPERGLOBAL, stmt) and not ESCAPERS.search(stmt):
                add(i, "HIGH", "xss-superglobal", "Request data echoed without escaping (reflected XSS).")
            elif uses_tainted(stmt) and not ESCAPERS.search(stmt):
                add(i, "HIGH", "xss-tainted",
                    "Variable holding unsanitised request data is echoed without escaping (reflected XSS).")
            elif re.search(r"\.\s*\$\w+|\$\w+\s*\.", stmt) and not ESCAPERS.search(stmt):
                add(i, "MEDIUM", "unescaped-output",
                    "String built with a variable is echoed without escaping.")
            elif re.search(r"(\becho\b|\bprint\b|<\?=)\s*\(?\s*\$", line) and not ESCAPERS.search(stmt):
                add(i, "MEDIUM", "unescaped-output",
                    "Variable echoed without esc_html()/esc_attr()/esc_url()/wp_kses_post().")
            elif re.search(r"\becho\s+(get_\w+|__)\s*\(", line) and not ESCAPERS.search(stmt):
                add(i, "MEDIUM", "unescaped-output",
                    "Function result echoed without escaping. Escape late, at output.")
        if re.search(r"(?<![\w>])(_e|_ex)\s*\(", line):
            add(i, "LOW", "unescaped-i18n", "_e() does not escape. Use esc_html_e() or esc_attr_e().")

        # Dangerous functions
        if re.search(r"(?<![\w>$])(eval|create_function|assert)\s*\(", line):
            add(i, "HIGH", "code-exec", "eval/create_function/assert can execute arbitrary code.")
        if re.search(r"(?<![\w>$:])(shell_exec|exec|system|passthru|proc_open|popen|pcntl_exec)\s*\(", line):
            add(i, "HIGH", "shell-exec", "Shell execution in theme/plugin code.")
        if re.search(r"preg_replace\s*\(\s*['\"](.).*\1[a-zA-Z]*e[a-zA-Z]*['\"]", line):
            add(i, "HIGH", "preg-e", "preg_replace with the /e modifier executes code.")
        if re.search(r"\bunserialize\s*\(", line):
            stmt = statement_from(lines, i)
            sev = "HIGH" if re.search(SUPERGLOBAL, stmt) else "MEDIUM"
            add(i, sev, "unserialize", "unserialize() on untrusted data allows object injection. Use JSON.")
        if re.search(r"\bextract\s*\(\s*" + SUPERGLOBAL, line):
            add(i, "HIGH", "extract-request", "extract() on request data lets visitors set any variable.")
        if re.search(r"\b(include|require)(_once)?\b[^;]*" + SUPERGLOBAL, line):
            add(i, "HIGH", "file-inclusion", "File path built from request data (local file inclusion).")
        if re.search(r"\bbase64_decode\s*\(", line):
            add(i, "LOW", "base64-decode", "base64_decode is common in injected malware. Check why it's here.")
        if re.search(r"\b(file_get_contents|fopen|readfile|unlink|file_put_contents)\s*\([^;]*" + SUPERGLOBAL, line):
            if re.search(r"\$_FILES\s*\[[^\]]+\]\s*\[\s*['\"]tmp_name['\"]\s*\]", line) \
                    and not re.search(r"\b(unlink|file_put_contents)\s*\(", line):
                if "is_uploaded_file" not in src and "wp_handle_upload" not in src:
                    add(i, "MEDIUM", "upload-read",
                        "Reads an uploaded file without is_uploaded_file(). Check capability, nonce, size and type too.")
            else:
                add(i, "HIGH", "file-access", "File operation on a path from request data.")

        # SQL
        m = re.search(r"\$wpdb\s*->\s*(query|get_results|get_row|get_var|get_col)\s*\(", line)
        if m:
            stmt = statement_from(lines, i, 10)
            if "prepare" not in stmt and (re.search(r"\.\s*\$\w+(?!->prefix)", stmt) or
                                          re.search(r"\"[^\"]*\$(?!wpdb->)\w+", stmt) or
                                          re.search(SUPERGLOBAL, stmt)):
                sev = "HIGH" if (re.search(SUPERGLOBAL, stmt) or uses_tainted(stmt)) else "MEDIUM"
                add(i, sev, "sql-unprepared", "Query includes a variable without $wpdb->prepare() (SQL injection).")

        # Variables interpolated into the SQL string inside prepare() bypass it
        if re.search(r"->\s*prepare\s*\(", line) or (i > 0 and re.search(r"->\s*prepare\s*\(\s*$", lines[i - 1])):
            stmt = statement_from(lines, i, 10)
            sql = re.search(r"prepare\s*\(\s*\"([^\"]*)\"", stmt)
            if sql:
                inner = re.findall(r"\$(?!wpdb\b)\w+", sql.group(1))
                if inner:
                    sev = "HIGH" if any(("$" + v.lstrip("$")) in tainted or uses_tainted("$" + v.lstrip("$")) for v in inner) else "MEDIUM"
                    add(i, sev, "sql-in-prepare",
                        "Variable placed directly in the SQL string passed to prepare(), so it is not escaped. "
                        "Use a placeholder, or an allow-list for ORDER BY / column names.")

        # esc_attr() on a URL lets javascript: through
        if re.search(r"(href|src|action|formaction)\s*=\s*[\"']\s*<\?php\s+echo\s+esc_attr\s*\(", line):
            add(i, "MEDIUM", "esc-attr-url", "esc_attr() on a URL allows javascript: links. Use esc_url().")

        # Raw request data used without sanitising
        if re.search(SUPERGLOBAL, line) and not SANITISERS.search(line) \
                and not re.search(r"(\becho\b|\bprint\b)", line) \
                and not re.search(r"\$_SERVER\s*\[\s*['\"]REQUEST_METHOD['\"]\s*\]", line):
            add(i, "MEDIUM", "unsanitised-input",
                "Request data used without wp_unslash() + sanitize_*() / absint() / validation.")

        # Redirects
        if re.search(r"\bwp_redirect\s*\([^;]*" + SUPERGLOBAL, line):
            add(i, "MEDIUM", "open-redirect", "Redirect target from request data. Use wp_safe_redirect().")

        # REST routes
        if "register_rest_route" in line:
            block = " ".join(lines[i:i + 25])
            end = block.find(");", block.find("register_rest_route"))
            block = block[: end if end != -1 else len(block)]
            if "permission_callback" not in block:
                add(i, "HIGH", "rest-no-permission",
                    "register_rest_route without permission_callback leaves the route open.")
            elif re.search(r"permission_callback['\"]?\s*=>\s*['\"]__return_true", block) and \
                    not re.search(r"__return_true['\"]?\s*,?\s*//", block):
                add(i, "LOW", "rest-public",
                    "Route is public (__return_true). Fine for public reads; add a comment saying why.")

        # AJAX / admin-post handlers
        hm = re.search(r"add_action\s*\(\s*['\"](wp_ajax_nopriv_|wp_ajax_|admin_post_nopriv_|admin_post_)(\w+)['\"]\s*,\s*['\"](\w+)['\"]", line)
        if hm:
            prefix, _, cb = hm.groups()
            body = find_function_body(src, cb)
            if body is None:
                continue
            if not re.search(r"(check_ajax_referer|wp_verify_nonce|check_admin_referer)\s*\(", body):
                add(i, "HIGH" if "nopriv" not in prefix else "MEDIUM", "handler-no-nonce",
                    f"Handler {cb}() has no nonce check (CSRF).")
            if "nopriv" not in prefix and "current_user_can" not in body:
                add(i, "HIGH", "handler-no-capability",
                    f"Handler {cb}() has no current_user_can() check. A nonce is not permission.")

    # Direct access guard for include files
    defines_code = re.search(r"^\s*(function\s+\w+|class\s+\w+|add_(action|filter)\s*\()", src, re.M)
    has_guard = re.search(r"\b(ABSPATH|WPINC)\b", src)
    basename = os.path.basename(path)
    if defines_code and not has_guard and basename not in ("index.php",):
        out.append(Finding(path, 1, "LOW", "no-abspath-guard",
                           "File defines code but has no `defined( 'ABSPATH' ) || exit;` guard.",
                           lines[0] if lines else ""))
    return out


def load_ignores(start):
    """Path prefixes from .secure-build-ignore at the repo root (one per line, # comments)."""
    d = os.path.abspath(start if os.path.isdir(start) else os.path.dirname(start))
    while True:
        f = os.path.join(d, ".secure-build-ignore")
        if os.path.isfile(f):
            with open(f, encoding="utf-8") as fh:
                pats = [l.strip().lstrip("./").rstrip("/") for l in fh if l.strip() and not l.lstrip().startswith("#")]
            return d, [p for p in pats if p]
        if os.path.isdir(os.path.join(d, ".git")) or os.path.dirname(d) == d:
            return d, []
        d = os.path.dirname(d)


def iter_php(paths):
    for root_path in paths:
        if os.path.isfile(root_path):
            if root_path.endswith(".php"):
                yield root_path
            continue
        base, ignores = load_ignores(root_path)
        for root, dirs, files in os.walk(root_path):
            rel = os.path.relpath(root, base).replace(os.sep, "/")
            rel = "" if rel == "." else rel + "/"
            dirs[:] = [d for d in dirs if d not in SKIP_DIRS and not d.startswith(".")
                       and not any((rel + d) == p or (rel + d).startswith(p + "/") for p in ignores)]
            for f in files:
                if f.endswith(".php") and not any((rel + f) == p for p in ignores):
                    yield os.path.join(root, f)


def main(argv):
    args = argv[1:]
    min_sev = "LOW"
    if "--min-severity" in args:
        k = args.index("--min-severity")
        min_sev = args[k + 1].upper()
        del args[k:k + 2]
    paths = args or ["."]
    findings = []
    count = 0
    for p in iter_php(paths):
        count += 1
        findings.extend(scan_file(p))
    order = {"HIGH": 0, "MEDIUM": 1, "LOW": 2}
    findings = [f for f in findings if order[f.sev] <= order.get(min_sev, 2)]
    findings.sort(key=lambda f: (order[f.sev], f.path, f.line))
    print(f"WordPress pattern scan: {count} PHP file(s)")
    if not findings:
        print("No findings. (This is a pattern scan, so still review handlers and queries by eye.)")
        return 0
    totals = {s: sum(1 for f in findings if f.sev == s) for s in order}
    print(f"High: {totals['HIGH']}  Medium: {totals['MEDIUM']}  Low: {totals['LOW']}\n")
    for f in findings:
        print(f"[{f.sev}] {f.path}:{f.line} ({f.rule}) {f.msg}")
        print(f"        {f.snippet}")
    return 2 if totals["HIGH"] else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
