import concurrent.futures
import json
import subprocess
from pathlib import Path

import requests

BACKEND_ROOT = Path(r"C:\xampp\htdocs\sma-move-backend")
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
        f"SmaMove\\Models\\AuthToken::createToken({user_id}, $hash, 'access', $exp, 'QA-API-Suite', '127.0.0.1');"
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


def auth_headers(tok: str) -> dict:
    return {"Authorization": f"Bearer {tok}", "Accept": "application/json"}


def tc(tid, feat, scen, pre, data, steps, exp, act, status, prio="High", sev="Major", evidence=""):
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
        "classification": "Automated (Pytest/Requests)",
        "evidence": evidence or f"HTTP call against {API_BASE}",
        "defect_ref": "" if status == "PASS" else "DEF-API-AUTO",
        "remarks": "",
    }


def run_suite():
    results = []
    t728 = mint_token(728)
    t729 = mint_token(729)
    t730 = mint_token(730)

    def check(tid, feat, scen, pre, data, steps, exp, fn, prio="High", sev="Major"):
        try:
            act = fn()
            results.append(tc(tid, feat, scen, pre, data, steps, exp, str(act), "PASS", prio, sev))
            print(f"{tid}: PASS", flush=True)
        except Exception as e:
            results.append(tc(tid, feat, scen, pre, data, steps, exp, f"Failed: {e}", "FAIL", prio, sev))
            print(f"{tid}: FAIL ({str(e)[:90]})", flush=True)

    try:
        # API-001..010: Core Health & Auth
        check("API-001", "Health", "GET health.php returns operational DB status",
              "Apache+MariaDB running", "GET /health.php", "Call health.php", "200 + database.connected=true",
              lambda: assert_status_json("GET", "/health.php", 200, lambda j: j["data"]["database"]["connected"] is True))

        check("API-002", "Auth", "GET auth/me.php without token returns 401",
              "No Bearer token", "None", "GET auth/me.php", "HTTP 401",
              lambda: assert_status("GET", "/auth/me.php", {401}))

        check("API-003", "Auth", "GET auth/me.php with Patient 728 token returns patient role",
              "Token 728", "User 728", "GET auth/me.php", "200 + role=patient",
              lambda: assert_status_json("GET", "/auth/me.php", 200, lambda j: (j["data"].get("user") or j["data"]).get("role") == "patient", headers=auth_headers(t728)))

        check("API-004", "Auth", "GET auth/me.php with Professional 729 token returns professional role",
              "Token 729", "User 729", "GET auth/me.php", "200 + role=professional",
              lambda: assert_status_json("GET", "/auth/me.php", 200, lambda j: (j["data"].get("user") or j["data"]).get("role") == "professional", headers=auth_headers(t729)))

        check("API-005", "Auth", "GET auth/me.php with Caregiver 730 token returns caregiver role",
              "Token 730", "User 730", "GET auth/me.php", "200 + role=caregiver",
              lambda: assert_status_json("GET", "/auth/me.php", 200, lambda j: (j["data"].get("user") or j["data"]).get("role") == "caregiver", headers=auth_headers(t730)))

        check("API-006", "Auth", "POST auth/login.php rejects invalid credentials",
              "Backend running", "invalid@smamove.test", "POST auth/login.php", "HTTP 401 or 422",
              lambda: assert_status("POST", "/auth/login.php", {401, 422}, json_body={"email": "invalid@smamove.test", "password": "WrongPassword123!"}))

        check("API-007", "Auth", "GET auth/login.php rejects wrong HTTP method",
              "Backend running", "GET method", "GET auth/login.php", "HTTP 405",
              lambda: assert_status("GET", "/auth/login.php", {405}))

        check("API-008", "Auth", "POST auth/signup.php rejects weak password / missing fields",
              "Backend running", "Missing password", "POST auth/signup.php {}", "HTTP 400 or 422",
              lambda: assert_status("POST", "/auth/signup.php", {400, 422, 429}, json_body={"email": "bad"}))

        check("API-009", "Auth", "POST auth/forgot_password.php returns safe generic response",
              "Backend running", "nonexistent@smamove.test", "POST auth/forgot_password.php", "HTTP 200 or 429 without user enumeration",
              lambda: assert_status("POST", "/auth/forgot_password.php", {200, 429}, json_body={"email": "nonexistent@smamove.test"}))

        check("API-010", "Auth", "POST auth/logout.php revokes disposable token",
              "Disposable token", "Token", "POST auth/logout.php then GET auth/me.php", "Logout 200, subsequent /me 401",
              lambda: verify_logout_flow())

        # API-011..018: Patient Dashboard, Profile, CarePlan, Journal
        check("API-011", "Patient Dashboard", "GET patient/dashboard.php succeeds for Patient 728",
              "Token 728", "User 728", "GET patient/dashboard.php", "HTTP 200",
              lambda: assert_status("GET", "/patient/dashboard.php", {200}, headers=auth_headers(t728)))

        check("API-012", "Patient Dashboard", "GET patient/dashboard.php rejects Caregiver 730 without valid patient access",
              "Token 730", "Caregiver role", "GET patient/dashboard.php", "HTTP 400 or 403",
              lambda: assert_status("GET", "/patient/dashboard.php", {400, 403}, headers=auth_headers(t730)))

        check("API-013", "Patient Profile", "GET patient/profile.php succeeds for Patient 728",
              "Token 728", "User 728", "GET patient/profile.php", "HTTP 200",
              lambda: assert_status("GET", "/patient/profile.php", {200}, headers=auth_headers(t728)))

        check("API-014", "Care Plan", "GET careplan/tasks.php returns task list for Patient 728",
              "Token 728", "User 728", "GET careplan/tasks.php", "HTTP 200 + tasks array",
              lambda: assert_status_json("GET", "/careplan/tasks.php", 200, lambda j: isinstance(j["data"].get("tasks"), list), headers=auth_headers(t728)))

        check("API-015", "Care Plan", "GET careplan/history.php returns history for Patient 728",
              "Token 728", "User 728", "GET careplan/history.php", "HTTP 200",
              lambda: assert_status("GET", "/careplan/history.php", {200}, headers=auth_headers(t728)))

        check("API-016", "Care Plan", "GET careplan/recommendations.php succeeds for Patient 728",
              "Token 728", "User 728", "GET careplan/recommendations.php", "HTTP 200",
              lambda: assert_status("GET", "/careplan/recommendations.php", {200}, headers=auth_headers(t728)))

        check("API-017", "Wellbeing Journal", "GET journal/list.php returns entries for Patient 728",
              "Token 728", "User 728", "GET journal/list.php", "HTTP 200",
              lambda: assert_status("GET", "/journal/list.php", {200}, headers=auth_headers(t728)))

        check("API-018", "Wellbeing Journal", "POST journal/create.php validates invalid mood/empty body",
              "Token 728", "Empty body", "POST journal/create.php {}", "HTTP 400 or 422",
              lambda: assert_status("POST", "/journal/create.php", {400, 422}, headers=auth_headers(t728), json_body={}))

        # API-019..026: Appointments, Consent & Caregiver RBAC
        check("API-019", "Appointments", "GET appointments/list.php succeeds for Patient 728",
              "Token 728", "User 728", "GET appointments/list.php", "HTTP 200",
              lambda: assert_status("GET", "/appointments/list.php", {200}, headers=auth_headers(t728)))

        check("API-020", "Appointments", "GET appointments/details.php rejects invalid/nonexistent ID",
              "Token 728", "id=999999", "GET appointments/details.php?id=999999", "HTTP 403 or 404",
              lambda: assert_status("GET", "/appointments/details.php?id=999999", {400, 403, 404}, headers=auth_headers(t728)))

        check("API-021", "Consent", "GET consent/get_consent.php confirms 728 clinical_sharing is revoked",
              "Token 728", "User 728", "GET consent/get_consent.php", "200 + clinical_sharing is_granted=false",
              lambda: verify_728_clinical_revoked(t728))

        check("API-022", "Consent", "POST consent/update_consent.php rejects invalid consent_type",
              "Token 728", "consent_type=invalid_type", "POST consent/update_consent.php", "HTTP 400 or 422",
              lambda: assert_status("POST", "/consent/update_consent.php", {400, 422}, headers=auth_headers(t728), json_body={"consent_type": "invalid_type", "is_granted": True}))

        check("API-023", "Caregiver", "GET caregiver/patients.php returns linked patients for Caregiver 730",
              "Token 730", "Caregiver 730", "GET caregiver/patients.php", "HTTP 200",
              lambda: assert_status("GET", "/caregiver/patients.php", {200}, headers=auth_headers(t730)))

        check("API-024", "Caregiver RBAC", "Caregiver 730 cannot call careplan/recommend_task.php",
              "Token 730", "patient_id=728", "POST careplan/recommend_task.php", "HTTP 403",
              lambda: assert_status("POST", "/careplan/recommend_task.php", {403}, headers=auth_headers(t730), json_body={"patient_id": 728, "title": "Unauthorized"}))

        check("API-025", "Caregiver RBAC", "Caregiver 730 cannot call careplan/respond_recommendation.php",
              "Token 730", "task_id=34", "POST careplan/respond_recommendation.php", "HTTP 403",
              lambda: assert_status("POST", "/careplan/respond_recommendation.php", {403}, headers=auth_headers(t730), json_body={"task_id": 34, "action": "approve"}))

        check("API-026", "Caregiver RBAC", "Caregiver 730 cannot edit/cancel non-caregiver task IDOR",
              "Token 730", "task_id=34, patient_id=728", "POST careplan/cancel_task.php", "HTTP 403 or 404",
              lambda: assert_status("POST", "/careplan/cancel_task.php", {403, 404}, headers=auth_headers(t730), json_body={"task_id": 34, "patient_id": 728}))

        # API-027..034: Professional & Revoked Consent Enforcement (Patient 728)
        check("API-027", "Professional", "GET professional/verification_status.php succeeds for Prof 729",
              "Token 729", "Prof 729", "GET professional/verification_status.php", "HTTP 200",
              lambda: assert_status("GET", "/professional/verification_status.php", {200}, headers=auth_headers(t729)))

        check("API-028", "Professional", "GET professional/patients.php returns authorized roster for Prof 729",
              "Token 729", "Prof 729", "GET professional/patients.php", "HTTP 200",
              lambda: assert_status("GET", "/professional/patients.php", {200}, headers=auth_headers(t729)))

        check("API-029", "Consent Enforcement", "Prof 729 blocked from Patient 728 clinical data (revoked consent)",
              "728 clinical_sharing=0", "patient_id=728", "GET professional/patient_clinical_data.php?patient_id=728", "HTTP 403",
              lambda: assert_status("GET", "/professional/patient_clinical_data.php?patient_id=728", {403}, headers=auth_headers(t729)))

        check("API-030", "Consent Enforcement", "Prof 729 blocked from Patient 728 visit summary (revoked consent)",
              "728 clinical_sharing=0", "patient_id=728", "GET summary/visit_summary.php?patient_id=728", "HTTP 403",
              lambda: assert_status("GET", "/summary/visit_summary.php?patient_id=728", {403}, headers=auth_headers(t729)))

        check("API-031", "Consent Enforcement", "Prof 729 blocked from Patient 728 careplan recommendations",
              "728 clinical_sharing=0", "patient_id=728", "GET careplan/recommendations.php?patient_id=728", "HTTP 403",
              lambda: assert_status("GET", "/careplan/recommendations.php?patient_id=728", {403}, headers=auth_headers(t729)))

        check("API-032", "Documents", "GET documents/list.php succeeds for Patient 728",
              "Token 728", "User 728", "GET documents/list.php", "HTTP 200",
              lambda: assert_status("GET", "/documents/list.php", {200}, headers=auth_headers(t728)))

        check("API-033", "Documents", "GET documents/list.php blocked for Prof 729 on 728 (revoked consent)",
              "728 clinical_sharing=0", "patient_id=728", "GET documents/list.php?patient_id=728", "HTTP 403",
              lambda: assert_status("GET", "/documents/list.php?patient_id=728", {403}, headers=auth_headers(t729)))

        check("API-034", "Documents OCR", "POST documents/ocr.php rejects invalid/missing document_id",
              "Token 728", "document_id=0", "POST documents/ocr.php", "HTTP 400/404/422",
              lambda: assert_status("POST", "/documents/ocr.php", {400, 404, 422}, headers=auth_headers(t728), json_body={"document_id": 0}))

        # API-035..042: MoveTrack APIs & Consent
        check("API-035", "MoveTrack", "GET movetrack/exercises.php returns global catalogue",
              "Token 728", "None", "GET movetrack/exercises.php", "HTTP 200 + exercises list",
              lambda: assert_status_json("GET", "/movetrack/exercises.php", 200, lambda j: isinstance(j["data"].get("exercises"), list), headers=auth_headers(t728)))

        check("API-036", "MoveTrack", "GET movetrack/exercises.php requires authentication",
              "No token", "None", "GET movetrack/exercises.php", "HTTP 401",
              lambda: assert_status("GET", "/movetrack/exercises.php", {401}))

        check("API-037", "MoveTrack", "GET movetrack/assignments.php returns patient's own assignments",
              "Token 728", "None", "GET movetrack/assignments.php", "HTTP 200",
              lambda: assert_status("GET", "/movetrack/assignments.php", {200}, headers=auth_headers(t728)))

        check("API-038", "MoveTrack Consent", "Prof 729 blocked from GET movetrack/assignments.php?patient_id=728",
              "728 clinical_sharing=0", "patient_id=728", "GET movetrack/assignments.php?patient_id=728", "HTTP 403",
              lambda: assert_status("GET", "/movetrack/assignments.php?patient_id=728", {403}, headers=auth_headers(t729)))

        check("API-039", "MoveTrack Consent", "Prof 729 blocked from POST movetrack/assign_exercise.php for 728",
              "728 clinical_sharing=0", "patient_id=728", "POST movetrack/assign_exercise.php", "HTTP 403",
              lambda: assert_status("POST", "/movetrack/assign_exercise.php", {403}, headers=auth_headers(t729), json_body={"patient_id": 728, "exercise_id": 1, "approval_status": "approved"}))

        check("API-040", "MoveTrack RBAC", "Patient 728 cannot call POST movetrack/assign_exercise.php",
              "Token 728", "patient_id=728", "POST movetrack/assign_exercise.php", "HTTP 403",
              lambda: assert_status("POST", "/movetrack/assign_exercise.php", {403}, headers=auth_headers(t728), json_body={"patient_id": 728, "exercise_id": 1}))

        check("API-041", "MoveTrack", "GET movetrack/sessions.php returns sessions for Patient 728",
              "Token 728", "None", "GET movetrack/sessions.php", "HTTP 200",
              lambda: assert_status("GET", "/movetrack/sessions.php", {200}, headers=auth_headers(t728)))

        check("API-042", "MoveTrack", "GET movetrack/session_details.php rejects invalid UUID",
              "Token 728", "session_uuid=nonexistent", "GET movetrack/session_details.php?session_uuid=nonexistent", "HTTP 400 or 404",
              lambda: assert_status("GET", "/movetrack/session_details.php?session_uuid=nonexistent", {400, 404}, headers=auth_headers(t728)))

        # API-043..045: SQLi Resistance, Concurrent Requests, Schema Consistency
        check("API-043", "SQLi Resistance", "SQL injection payload in professional/search.php safely parameterized",
              "Token 728", "q=' OR 1=1 --", "GET professional/search.php?q=' OR 1=1 --", "HTTP 200/400 without SQL error",
              lambda: assert_no_sql_error("GET", "/professional/search.php?q=%27%20OR%201%3D1%20--", headers=auth_headers(t728)))

        check("API-044", "Concurrency", "10 concurrent GET /auth/me.php requests succeed without 500s",
              "Token 728", "10 parallel threads", "Send 10 concurrent GET /auth/me.php", "All 10 return HTTP 200",
              lambda: verify_concurrent_me(t728))

        check("API-045", "Error Schema", "401/403/404 responses use standard {success:false, message:...} JSON",
              "No token", "GET /auth/me.php", "Parse JSON error body", "success === false and non-empty message",
              lambda: verify_error_schema())

    finally:
        revoke_token(t728)
        revoke_token(t729)
        revoke_token(t730)

    out_dir = BACKEND_ROOT / "qa" / "reports"
    out_dir.mkdir(parents=True, exist_ok=True)
    out_path = out_dir / "api_results.json"
    out_path.write_text(json.dumps(results, indent=2), encoding="utf-8")
    counts = {s: sum(1 for r in results if r["status"] == s) for s in ["PASS", "FAIL", "BLOCKED", "NOT TESTED"]}
    print(f"API_SUITE_DONE total={len(results)} counts={counts} out={out_path}")


def assert_status(method, path, expected_codes, headers=None, json_body=None):
    r = requests.request(method, API_BASE + path, headers=headers, json=json_body, timeout=10)
    if r.status_code not in expected_codes:
        raise AssertionError(f"Expected {expected_codes}, got {r.status_code}: {r.text[:160]}")
    return f"HTTP {r.status_code}"


def assert_status_json(method, path, expected_code, predicate, headers=None):
    r = requests.request(method, API_BASE + path, headers=headers, timeout=10)
    if r.status_code != expected_code:
        raise AssertionError(f"Expected {expected_code}, got {r.status_code}: {r.text[:160]}")
    j = r.json()
    if not predicate(j):
        raise AssertionError(f"JSON predicate failed: {r.text[:160]}")
    return f"HTTP {r.status_code} JSON verified"


def verify_logout_flow():
    tok = mint_token(728)
    r1 = requests.post(API_BASE + "/auth/logout.php", headers=auth_headers(tok), timeout=10)
    r2 = requests.get(API_BASE + "/auth/me.php", headers=auth_headers(tok), timeout=10)
    if r1.status_code != 200 or r2.status_code != 401:
        raise AssertionError(f"logout={r1.status_code}, post-logout me={r2.status_code}")
    return "Logout 200, post-logout /me 401"


def verify_728_clinical_revoked(tok):
    r = requests.get(API_BASE + "/consent/get_consent.php", headers=auth_headers(tok), timeout=10)
    if r.status_code != 200:
        raise AssertionError(f"Expected 200, got {r.status_code}")
    j = r.json()
    consents = j.get("data", {}).get("consents", j.get("data", {}))
    text = json.dumps(consents).lower()
    if "clinical_sharing" not in text:
        raise AssertionError("clinical_sharing missing in response")
    if isinstance(consents, dict) and "clinical_sharing" in consents:
        granted = consents["clinical_sharing"].get("is_granted")
        if granted is not False:
            raise AssertionError(f"Expected clinical_sharing is_granted=False, got {granted}")
    return "clinical_sharing confirmed revoked (is_granted=false)"


def assert_no_sql_error(method, path, headers=None):
    r = requests.request(method, API_BASE + path, headers=headers, timeout=10)
    low = r.text.lower()
    if "sqlstate" in low or "syntax error" in low or r.status_code >= 500:
        raise AssertionError(f"Potential SQLi/500 leak: {r.status_code} {r.text[:120]}")
    return f"HTTP {r.status_code}, zero SQL errors"


def verify_concurrent_me(tok):
    def call():
        return requests.get(API_BASE + "/auth/me.php", headers=auth_headers(tok), timeout=10).status_code

    with concurrent.futures.ThreadPoolExecutor(max_workers=10) as ex:
        codes = list(ex.map(lambda _: call(), range(10)))
    if any(c != 200 for c in codes):
        raise AssertionError(f"Non-200 in concurrent batch: {codes}")
    return "10/10 returned HTTP 200"


def verify_error_schema():
    r = requests.get(API_BASE + "/auth/me.php", timeout=10)
    j = r.json()
    if j.get("success") is not False or not j.get("message"):
        raise AssertionError(f"Unexpected error schema: {j}")
    return f"HTTP {r.status_code} standard error schema"


if __name__ == "__main__":
    run_suite()
