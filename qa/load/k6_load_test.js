import http from 'k6/http';
import { check, sleep } from 'k6';

export const options = {
  stages: [
    { duration: '15s', target: 10 },
    { duration: '20s', target: 25 },
    { duration: '20s', target: 50 },
    { duration: '10s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.02'],
    http_req_duration: ['p(95)<2000'],
  },
};

const BASE = __ENV.API_BASE || 'http://localhost/sma-move-backend/api';
const TOKEN = __ENV.BEARER_TOKEN || '';

export default function () {
  const headers = TOKEN ? { Authorization: `Bearer ${TOKEN}` } : {};
  const r1 = http.get(`${BASE}/health.php`);
  check(r1, { 'health 200': (r) => r.status === 200 });

  if (TOKEN) {
    const r2 = http.get(`${BASE}/patient/dashboard.php`, { headers });
    check(r2, { 'dashboard 200': (r) => r.status === 200 });
    const r3 = http.get(`${BASE}/movetrack/sessions.php`, { headers });
    check(r3, { 'sessions 200': (r) => r.status === 200 });
  }
  sleep(0.5);
}
