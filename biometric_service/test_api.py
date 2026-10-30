#!/usr/bin/env python3
"""
Test the PHP punch endpoint without a real device.

    cd biometric_service
    python test_api.py
"""
from dotenv import load_dotenv
load_dotenv()

import requests, config
from datetime import datetime

URL = config.API_PUNCH_ENDPOINT
print(f"Testing: {URL}\n")

# Test 1 – valid punch
payload = {
    "deviceSn":  "TEST-SN-001",
    "bioUserId": "99",
    "punchTime": datetime.now().strftime("%Y-%m-%d %H:%M:%S"),
    "verifyMode": 1,
    "inOutState": 0,
    "direction":  "in",
}
r = requests.post(URL, json=payload, timeout=10)
print(f"Test 1 – new punch:     HTTP {r.status_code}  {r.json()}")

# Test 2 – same payload → duplicate
r2 = requests.post(URL, json=payload, timeout=10)
print(f"Test 2 – duplicate:     HTTP {r2.status_code}  {r2.json()}")

# Test 3 – missing field
bad = {k: v for k, v in payload.items() if k != "direction"}
r3 = requests.post(URL, json=bad, timeout=10)
print(f"Test 3 – missing field: HTTP {r3.status_code}  {r3.json()}")

print("\nAll tests done.")
