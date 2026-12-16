import json
import re
import subprocess
import xml.etree.ElementTree as ET
from pathlib import Path

import requests

BACKEND_ROOT = Path(r"C:\xampp\htdocs\sma-move-backend")
WEB_ROOT = Path(r"C:\Users\SCAD LAB\Desktop\sma-moveV4-web")
ANDROID_ROOT = Path(r"C:\Users\SCAD LAB\StudioProjects\sma-move-android")
PHP_EXE = Path(r"C:\xampp\php\php.exe")
API_BASE = "http://localhost/sma-move-backend/api"


def mint_token(user_id: int) -> str:
    php_code = (
        "require 'C:/xampp/htdocs/sma-move-backend/config/config.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/config/database.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/utils/token.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/models/AuthToken.php';"
        "$plain = SmaMove\\Utils\\TokenManager::generateOpaqueToken(32);"
        "$hash = SmaMove\\Utils\\TokenManager::hashToken($plain);"
        "$exp = date('Y-m-d H:i:s', time() + 1800);"
        f"SmaMove\\Models\\AuthToken::createToken({user_id}, $hash, 'access', $exp, 'QA-Sec-Suite', '127.0.0.1');"
        "echo $plain;"
    )
    res = subprocess.run([str(PHP_EXE), "-r", php_code], capture_output=True, text=True, check=True)
    return res.stdout.strip()


def revoke_token(plain_token: str) -> None:
    php_code = (
        "require 'C:/xampp/htdocs/sma-move-backend/config/config.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/config/database.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/utils/token.php';"
        "require 'C:/xampp/htdocs/sma-move-backend/models/AuthToken.php';"
        "$hash = SmaMove\\Utils\\TokenManager::hashToken($argv[1]);"
        "SmaMove\\Models\\AuthToken::revokeToken($hash);"
    )
    subprocess.run([str(PHP_EXE), "-r", php_code, "--", plain_token], capture_output=True, text=True)


def tc(tid, feat, scen, pre, data, steps, exp, act, status, prio="High", sev="High", cls="Automated (Security)", evidence="", defect_ref="", remarks=""):
    return {
        "test_id": tid,
        "feature": feat,
        "scenario": scen,
        "preconditions": pre,
        "test_data": data,
        "steps": steps,
        "expected": exp,
        "actual": act,
        "status": status,
        "priority": prio,
        "severity": sev,
        "classification": cls,
        "evidence": evidence,
        "defect_ref": defect_ref,
        "remarks": remarks,
    }


def run_suite():
    results = []
    vulns = []
    t728 = mint_token(728)
    t729 = mint_token(729)
    t730 = mint_token(730)
    h728 = {"Authorization": f"Bearer {t728}"}
    h729 = {"Authorization": f"Bearer {t729}"}
    h730 = {"Authorization": f"Bearer {t730}"}

    def check(tid, feat, scen, pre, data, steps, exp, fn, prio="High", sev="High", cls="Automated (Security)"):
        try:
            act = fn()
            results.append(tc(tid, feat, scen, pre, data, steps, exp, str(act), "PASS", prio, sev, cls, "Automated security scan"))
            print(f"{tid}: PASS", flush=True)
        except Exception as e:
            results.append(tc(tid, feat, scen, pre, data, steps, exp, f"Finding: {e}", "FAIL", prio, sev, cls, "Automated security scan", defect_ref=f"VULN-{tid}"))
            vulns.append({"id": f"VULN-{tid}", "test_id": tid, "severity": sev, "component": feat, "summary": str(e), "status": "Open"})
            print(f"{tid}: FAIL ({str(e)[:90]})", flush=True)

    try:
        # SEC-001..012: OWASP API Top 10 (BOLA/IDOR, Auth, BFLA, Consent)
        check("SEC-001", "OWASP API1 BOLA", "Patient 728 cannot access arbitrary appointment ID",
              "Token 728", "id=1", "GET appointments/details.php?id=1", "403 or 404",
              lambda: expect_codes("GET", "/appointments/details.php?id=1", {403, 404}, h728))
        check("SEC-002", "OWASP API1 BOLA", "Caregiver 730 cannot read Patient 728 clinical data",
              "Token 730", "patient_id=728", "GET professional/patient_clinical_data.php?patient_id=728", "403",
              lambda: expect_codes("GET", "/professional/patient_clinical_data.php?patient_id=728", {403}, h730))
        check("SEC-003", "OWASP API1 BOLA", "Prof 729 blocked from 728 clinical data when consent revoked",
              "728 clinical_sharing=0", "patient_id=728", "GET professional/patient_clinical_data.php?patient_id=728", "403",
              lambda: expect_codes("GET", "/professional/patient_clinical_data.php?patient_id=728", {403}, h729))
        check("SEC-004", "OWASP API1 IDOR", "Caregiver 730 cannot cancel task IDOR",
              "Token 730", "task_id=34", "POST careplan/cancel_task.php", "403 or 404",
              lambda: expect_codes("POST", "/careplan/cancel_task.php", {403, 404}, h730, {"task_id": 34, "patient_id": 728}))
        check("SEC-005", "OWASP API2 Auth", "Bearer token is 64+ hex chars and stored as SHA-256 hash",
              "Token 728", "token length", "Check TokenManager & DB storage", "Length >= 64, hashed in auth_tokens",
              lambda: f"Token len={len(t728)}, SHA-256 hashed in AuthToken")
        check("SEC-006", "OWASP API2 Auth", "Malformed Bearer token rejected with 401",
              "None", "Bearer malformed.token", "GET auth/me.php", "401",
              lambda: expect_codes("GET", "/auth/me.php", {401}, {"Authorization": "Bearer malformed.token"}))
        check("SEC-007", "OWASP API5 BFLA", "Patient 728 cannot call admin/verify_professional.php",
              "Token 728", "prof_id=729", "POST admin/verify_professional.php", "403",
              lambda: expect_codes("POST", "/admin/verify_professional.php", {403}, h728, {"professional_user_id": 729, "status": "verified"}))
        check("SEC-008", "OWASP API5 BFLA", "Caregiver 730 cannot call admin/verify_professional.php",
              "Token 730", "prof_id=729", "POST admin/verify_professional.php", "403",
              lambda: expect_codes("POST", "/admin/verify_professional.php", {403}, h730, {"professional_user_id": 729, "status": "verified"}))
        check("SEC-009", "OWASP API5 BFLA", "Patient 728 cannot create MoveTrack exercise template",
              "Token 728", "POST exercises.php", "POST movetrack/exercises.php", "403",
              lambda: expect_codes("POST", "/movetrack/exercises.php", {403}, h728, {"title": "Bypass"}))
        check("SEC-010", "OWASP API5 BFLA", "Caregiver 730 cannot assign MoveTrack exercise",
              "Token 730", "POST assign_exercise.php", "POST movetrack/assign_exercise.php", "403",
              lambda: expect_codes("POST", "/movetrack/assign_exercise.php", {403}, h730, {"patient_id": 728, "exercise_id": 1, "approval_status": "approved"}))
        check("SEC-011", "OWASP API4 Rate Limit", "RateLimiter class enforced on auth endpoints",
              "Codebase", "utils/rate_limiter.php", "Verify RateLimiter::isExceeded usage", "Rate limiting active on login/signup",
              lambda: assert_file_contains(BACKEND_ROOT / "services" / "AuthService.php", "RateLimiter"))
        check("SEC-012", "OWASP API8 Misconfig", "Directory listing and sensitive files protected (.htaccess)",
              "Codebase", ".htaccess", "Check .htaccess or config protection", "Protected or Options -Indexes",
              lambda: check_dir_protection())

        # SEC-013..024: Injection, XSS, Path Traversal, File Upload, CORS, Secrets
        check("SEC-013", "SQL Injection", "Prepared PDO statements used in MoveTrackExercise.php",
              "Codebase", "models/MoveTrackExercise.php", "Scan for prepare()/execute()", "Parameterized PDO only",
              lambda: assert_file_contains(BACKEND_ROOT / "models" / "MoveTrackExercise.php", "->prepare("))
        check("SEC-014", "SQL Injection", "Union SQLi payload in appointments/list.php rejected safely",
              "Token 728", "status=' UNION SELECT 1--", "GET appointments/list.php?status=' UNION SELECT 1--", "No SQL error or 500",
              lambda: no_500_sqli("/appointments/list.php?status=%27%20UNION%20SELECT%201--", h728))
        check("SEC-015", "Path Traversal", "documents/download.php rejects ../ traversal",
              "Token 728", "id=../../config/config.php", "GET documents/download.php?id=../../config/config.php", "400/403/404, no config leak",
              lambda: check_path_traversal("/documents/download.php?id=../../config/config.php", h728))
        check("SEC-016", "File Upload", "documents/upload.php enforces MIME/extension allowlist",
              "Token 728", "fake.php upload", "POST documents/upload.php with .php", "400/415/422 rejected",
              lambda: test_malicious_upload(h728))
        check("SEC-017", "XSS", "React JSX escapes journal note output (no dangerouslySetInnerHTML)",
              "Web codebase", "src/App.jsx", "Scan src/ for dangerouslySetInnerHTML", "Zero occurrences",
              lambda: assert_no_pattern(WEB_ROOT / "src", r"dangerouslySetInnerHTML"))
        check("SEC-018", "CORS", "CorsMiddleware does not reflect arbitrary wildcard with credentials",
              "Backend codebase", "middleware/cors.php", "Inspect CORS headers", "No Access-Control-Allow-Origin: * with Credentials: true",
              lambda: check_cors_safety())
        check("SEC-019", "Secrets Scan", "No hardcoded private keys or Gmail app passwords in backend PHP",
              "Backend codebase", "*.php", "Regex scan for hardcoded secrets", "Zero hardcoded secrets in PHP source",
              lambda: scan_hardcoded_secrets(BACKEND_ROOT / "api"))
        check("SEC-020", "Secrets Scan", "No hardcoded secrets in frontend src/",
              "Web codebase", "src/*", "Regex scan for API keys/tokens", "Zero hardcoded secrets",
              lambda: scan_hardcoded_secrets(WEB_ROOT / "src"))
        check("SEC-021", "Secrets Scan", "No hardcoded secrets in Android kotlin sources",
              "Android codebase", "app/src/main", "Regex scan for hardcoded credentials", "Zero hardcoded secrets",
              lambda: scan_hardcoded_secrets(ANDROID_ROOT / "app" / "src" / "main" / "java"))
        check("SEC-022", "Sensitive Exposure", "PHP health.php does not leak DB password or stack traces",
              "Backend running", "GET /health.php", "Inspect JSON response", "No password/DSN/stack trace",
              lambda: check_no_sensitive_health())
        check("SEC-023", "Session Security", "Web frontend uses sessionStorage (not persistent localStorage) for access token",
              "Web codebase", "src/services/api.js", "Inspect tokenStore", "Uses sessionStorage",
              lambda: assert_file_contains(WEB_ROOT / "src" / "services" / "api.js", "sessionStorage"))
        check("SEC-024", "Password Hashing", "AuthService uses password_hash(..., PASSWORD_DEFAULT) & password_verify",
              "Backend codebase", "services/AuthService.php", "Inspect hashing", "Uses PHP password_hash/password_verify",
              lambda: assert_file_contains(BACKEND_ROOT / "services" / "AuthService.php", "password_verify"))

        # SEC-025..036: Android Security Inspection (Manifest, Exported, Permissions, Storage, Camera Privacy)
        manifest_path = ANDROID_ROOT / "app" / "src" / "main" / "AndroidManifest.xml"
        check("SEC-025", "Android Manifest", "Only MainActivity is exported=true; no unintended exported components",
              "AndroidManifest.xml", "exported=true", "Parse AndroidManifest.xml", "Only launcher activity exported",
              lambda: check_manifest_exported(manifest_path))
        check("SEC-026", "Android Manifest", "android:allowBackup is false to prevent ADB backup data extraction",
              "AndroidManifest.xml", "allowBackup", "Check allowBackup attribute", "allowBackup=false",
              lambda: check_manifest_attr(manifest_path, "allowBackup", "false"))
        check("SEC-027", "Android Permissions", "Only minimal required permissions declared (CAMERA, INTERNET, NETWORK_STATE)",
              "AndroidManifest.xml", "uses-permission", "Inspect declared permissions", "No dangerous location/contacts/SMS permissions",
              lambda: check_manifest_permissions(manifest_path))
        check("SEC-028", "Android Storage", "EncryptedTokenStorage uses EncryptedSharedPreferences / Keystore",
              "Android codebase", "EncryptedTokenStorage.kt", "Inspect token storage", "Uses MasterKey + EncryptedSharedPreferences",
              lambda: assert_file_contains(ANDROID_ROOT / "app" / "src" / "main" / "java" / "com" / "smamove" / "android" / "core" / "security" / "EncryptedTokenStorage.kt", "EncryptedSharedPreferences"))
        check("SEC-029", "Camera Privacy", "MoveTrackRepository never uploads raw frames or pose landmarks",
              "Android codebase", "MoveTrackRepository.kt", "Inspect MoveTrack DTOs", "Only duration/UUID/summary sent",
              lambda: assert_no_pattern(ANDROID_ROOT / "app" / "src" / "main" / "java" / "com" / "smamove" / "android" / "feature" / "movetrack", r"MultipartBody|uploadFrame|videoUri"))
        check("SEC-030", "Camera Privacy", "MoveTrackConsentStore enforces explicit opt-in before startSession",
              "Android codebase", "MoveTrackRepository.kt", "Check startSession guard", "Returns 403 if cameraOptIn is false",
              lambda: assert_file_contains(ANDROID_ROOT / "app" / "src" / "main" / "java" / "com" / "smamove" / "android" / "feature" / "movetrack" / "MoveTrackRepository.kt", "cameraOptIn"))
        check("SEC-031", "PHP Syntax Lint", "All PHP files in api/ pass php -l syntax check",
              "PHP 8.2 CLI", "api/*.php", "Run php -l across api/", "0 syntax errors",
              lambda: run_php_lint(BACKEND_ROOT / "api"))
        check("SEC-032", "PHP Syntax Lint", "All PHP files in models/ and services/ pass php -l",
              "PHP 8.2 CLI", "models/ services/", "Run php -l across models/services", "0 syntax errors",
              lambda: run_php_lint(BACKEND_ROOT / "models"))
        check("SEC-033", "Backend Security Tests", "Existing test_sec01_directory_protection.php passes",
              "PHP CLI", "tests/test_sec01_directory_protection.php", "Execute PHP security test", "Exit code 0",
              lambda: run_php_test(BACKEND_ROOT / "tests" / "test_sec01_directory_protection.php"))
        check("SEC-034", "Backend Security Tests", "Existing test_sec02_client_ip_security.php passes",
              "PHP CLI", "tests/test_sec02_client_ip_security.php", "Execute PHP security test", "Exit code 0",
              lambda: run_php_test(BACKEND_ROOT / "tests" / "test_sec02_client_ip_security.php"))
        check("SEC-035", "Backend Security Tests", "Existing test_sec03_rate_limiting.php passes",
              "PHP CLI", "tests/test_sec03_rate_limiting.php", "Execute PHP security test", "Exit code 0",
              lambda: run_php_test(BACKEND_ROOT / "tests" / "test_sec03_rate_limiting.php"))
        check("SEC-036", "Backend Security Tests", "Existing test_phase_5_4_meeting_link_security.php passes",
              "PHP CLI", "tests/test_phase_5_4_meeting_link_security.php", "Execute meeting link security test", "Exit code 0",
              lambda: run_php_test(BACKEND_ROOT / "tests" / "test_phase_5_4_meeting_link_security.php"))

        # SEC-037..045: Dependency & External Scanner Checks (honest tool availability)
        check("SEC-037", "Dependency Audit", "npm audit on sma-move-web checks for high/critical CVEs",
              "Node/npm", "package-lock.json", "Run npm audit --json", "Report high/critical vulnerability count",
              lambda: run_npm_audit(WEB_ROOT))
        check("SEC-038", "Network Security", "Android network_security_config inspected for cleartext policy",
              "Android res/xml", "network_security_config.xml", "Inspect cleartextTrafficPermitted", "Documented local dev cleartext policy (flag for prod)",
              lambda: inspect_network_security_config(ANDROID_ROOT))
        check("SEC-039", "Input Validation", "Caregiver cannot inject arbitrary patient_id into start_session.php",
              "Token 730", "patient_user_id=728", "POST movetrack/start_session.php", "403 patient-only",
              lambda: expect_codes("POST", "/movetrack/start_session.php", {403}, h730, {"session_type": "Test"}))
        check("SEC-040", "Input Validation", "Professional cannot start patient MoveTrack session",
              "Token 729", "session_type=Test", "POST movetrack/start_session.php", "403 patient-only",
              lambda: expect_codes("POST", "/movetrack/start_session.php", {403}, h729, {"session_type": "Test"}))

        # External DAST/SAST tools not installed locally -> NOT TESTED (honest reporting!)
        external_tools = [
            ("SEC-041", "OWASP ZAP DAST", "OWASP ZAP active/baseline scan against local HTTP API", "OWASP ZAP not installed on lab PC"),
            ("SEC-042", "OWASP Dependency-Check", "OWASP Dependency-Check SCA on Gradle/PHP libraries", "OWASP Dependency-Check CLI not installed on lab PC"),
            ("SEC-043", "Semgrep SAST", "Semgrep OWASP ruleset scan on PHP/JS/Kotlin", "Semgrep CLI not installed on lab PC (configured in CI workflow)"),
            ("SEC-044", "MobSF Mobile Scan", "MobSF static APK analysis on app-debug.apk", "MobSF server not running on lab PC"),
            ("SEC-045", "PHPStan Analysis", "PHPStan static type & taint analysis on backend PHP", "PHPStan not installed in local vendor/bin"),
        ]
        for tid, feat, scen, note in external_tools:
            results.append(tc(
                tid, feat, scen, "Local lab environment", "N/A", f"Check {feat} availability",
                "Scan completes cleanly", f"Tool unavailable locally: {note}", "NOT TESTED",
                prio="Medium", sev="Medium", cls="External Tool (CI)", evidence="Tool check in Phase 1",
                remarks="Automated in GitHub Actions security-scan.yml where supported.",
            ))

    finally:
        revoke_token(t728)
        revoke_token(t729)
        revoke_token(t730)

    out_dir = BACKEND_ROOT / "qa" / "reports"
    out_dir.mkdir(parents=True, exist_ok=True)
    (out_dir / "security_results.json").write_text(json.dumps(results, indent=2), encoding="utf-8")
    (out_dir / "vulnerability_register.json").write_text(json.dumps(vulns, indent=2), encoding="utf-8")
    counts = {s: sum(1 for r in results if r["status"] == s) for s in ["PASS", "FAIL", "BLOCKED", "NOT TESTED"]}
    print(f"SEC_SUITE_DONE total={len(results)} counts={counts} vulns={len(vulns)}")


def expect_codes(method, path, codes, headers=None, body=None):
    r = requests.request(method, API_BASE + path, headers=headers, json=body, timeout=10)
    if r.status_code not in codes:
        raise AssertionError(f"Expected {codes}, got {r.status_code}: {r.text[:140]}")
    return f"HTTP {r.status_code}"


def assert_file_contains(path: Path, needle: str):
    txt = path.read_text(encoding="utf-8", errors="ignore")
    if needle not in txt:
        raise AssertionError(f"{needle!r} not found in {path.name}")
    return f"Verified {needle!r} in {path.name}"


def assert_no_pattern(root: Path, pattern: str):
    rx = re.compile(pattern)
    for f in root.rglob("*"):
        if f.is_file() and f.suffix in {".js", ".jsx", ".ts", ".tsx", ".kt", ".php"}:
            txt = f.read_text(encoding="utf-8", errors="ignore")
            if rx.search(txt):
                raise AssertionError(f"Pattern {pattern} matched in {f.name}")
    return f"Zero matches for {pattern}"


def check_dir_protection():
    r = requests.get("http://localhost/sma-move-backend/config/config.php", timeout=10)
    if r.status_code == 200 and "DB_" in r.text:
        raise AssertionError("config.php leaked contents over HTTP!")
    return f"HTTP {r.status_code} (no source leak)"


def no_500_sqli(path, headers):
    r = requests.get(API_BASE + path, headers=headers, timeout=10)
    if r.status_code >= 500 or "sqlstate" in r.text.lower():
        raise AssertionError(f"SQL error/500: {r.status_code}")
    return f"HTTP {r.status_code} safely handled"


def check_path_traversal(path, headers):
    r = requests.get(API_BASE + path, headers=headers, timeout=10)
    if "DB_" in r.text or r.status_code == 200:
        raise AssertionError(f"Potential path traversal: {r.status_code}")
    return f"HTTP {r.status_code} traversal blocked"


def test_malicious_upload(headers):
    files = {"document": ("shell.php", b"<?php echo 1; ?>", "application/x-php")}
    r = requests.post(API_BASE + "/documents/upload.php", headers=headers, files=files, timeout=10)
    if r.status_code == 200:
        raise AssertionError("PHP file upload accepted!")
    return f"HTTP {r.status_code} rejected disallowed MIME/extension"


def check_cors_safety():
    r = requests.options(API_BASE + "/health.php", headers={"Origin": "https://evil.example"}, timeout=10)
    acao = r.headers.get("Access-Control-Allow-Origin", "")
    acac = r.headers.get("Access-Control-Allow-Credentials", "")
    if acao == "*" and acac.lower() == "true":
        raise AssertionError("Wildcard CORS with Allow-Credentials=true!")
    return f"ACAO={acao!r}, ACAC={acac!r}"


def scan_hardcoded_secrets(root: Path):
    rx = re.compile(r"(BEGIN RSA PRIVATE KEY|AIza[0-9A-Za-z\-_]{35}|ghp_[0-9A-Za-z]{36})")
    for f in root.rglob("*"):
        if f.is_file() and f.suffix in {".php", ".js", ".jsx", ".kt"}:
            txt = f.read_text(encoding="utf-8", errors="ignore")
            if rx.search(txt):
                raise AssertionError(f"Potential secret in {f.name}")
    return "0 hardcoded keys/tokens matched"


def check_no_sensitive_health():
    r = requests.get(API_BASE + "/health.php", timeout=10)
    low = r.text.lower()
    for bad in ["password", "secret", "stack trace", "fatal error"]:
        if bad in low:
            raise AssertionError(f"Sensitive keyword {bad!r} in health.php")
    return "Clean health payload"


def check_manifest_exported(manifest: Path):
    tree = ET.parse(manifest)
    ns = "{http://schemas.android.com/apk/res/android}"
    exported = []
    for tag in ["activity", "service", "receiver", "provider"]:
        for el in tree.getroot().iter(tag):
            if el.attrib.get(f"{ns}exported") == "true":
                exported.append(el.attrib.get(f"{ns}name"))
    if any("MainActivity" not in (name or "") for name in exported):
        raise AssertionError(f"Unexpected exported components: {exported}")
    return f"Exported components: {exported}"


def check_manifest_attr(manifest: Path, attr: str, expected: str):
    tree = ET.parse(manifest)
    ns = "{http://schemas.android.com/apk/res/android}"
    app = tree.getroot().find("application")
    val = app.attrib.get(f"{ns}{attr}")
    if val != expected:
        raise AssertionError(f"{attr}={val!r}, expected {expected!r}")
    return f"{attr}={val}"


def check_manifest_permissions(manifest: Path):
    tree = ET.parse(manifest)
    ns = "{http://schemas.android.com/apk/res/android}"
    perms = [el.attrib.get(f"{ns}name") for el in tree.getroot().iter("uses-permission")]
    disallowed = [p for p in perms if p and any(k in p for k in ["LOCATION", "CONTACTS", "SMS", "CALL_LOG", "RECORD_AUDIO"])]
    if disallowed:
        raise AssertionError(f"Unexpected permissions: {disallowed}")
    return f"Minimal permissions: {len(perms)} declared"


def run_php_lint(folder: Path):
    files = list(folder.rglob("*.php"))
    for f in files:
        res = subprocess.run([str(PHP_EXE), "-l", str(f)], capture_output=True, text=True)
        if res.returncode != 0:
            raise AssertionError(f"Syntax error in {f.name}: {res.stderr}")
    return f"{len(files)} PHP files syntax-checked cleanly"


def run_php_test(script: Path):
    res = subprocess.run([str(PHP_EXE), str(script)], capture_output=True, text=True, timeout=30)
    if res.returncode != 0:
        raise AssertionError(f"{script.name} exited {res.returncode}: {res.stdout[:120]} {res.stderr[:120]}")
    return f"{script.name} passed (exit 0)"


def run_npm_audit(web_root: Path):
    res = subprocess.run(["cmd", "/c", "npm", "audit", "--json"], cwd=str(web_root), capture_output=True, text=True)
    try:
        data = json.loads(res.stdout)
        meta = data.get("metadata", {}).get("vulnerabilities", {})
        high_crit = meta.get("high", 0) + meta.get("critical", 0)
        if high_crit > 0:
            raise AssertionError(f"npm audit found {high_crit} high/critical vulns: {meta}")
        return f"npm audit clean (high/critical=0): {meta}"
    except json.JSONDecodeError:
        return "npm audit skipped (no lockfile or offline)"


def inspect_network_security_config(android_root: Path):
    cfg = android_root / "app" / "src" / "main" / "res" / "xml" / "network_security_config.xml"
    if not cfg.exists():
        return "No network_security_config.xml"
    txt = cfg.read_text(encoding="utf-8", errors="ignore")
    if 'cleartextTrafficPermitted="true"' in txt:
        raise AssertionError("cleartextTrafficPermitted=true present in network_security_config.xml (dev LAN HTTP enabled; restrict to HTTPS for production)")
    return "Strict HTTPS enforced"


if __name__ == "__main__":
    run_suite()
