#!/usr/bin/env python3
"""
Quick diagnostic for ESSL x2008 (SN: NFZ8255100162)
Run this BEFORE starting main.py to verify the device is reachable.

    cd biometric_service
    python test_device.py
"""
from dotenv import load_dotenv
load_dotenv()

import config

print("=" * 55)
print("  Biometric Device Diagnostic")
print("=" * 55)
print(f"  Target  : {config.DEVICE_IP}:{config.DEVICE_PORT}")
print(f"  SN      : {config.DEVICE_SN}")
print(f"  Comm Key: 0  (TCP mode)")
print("=" * 55)

# Step 1 – basic ping via socket
import socket
print(f"\n[1] TCP port check {config.DEVICE_IP}:{config.DEVICE_PORT} …", end=" ", flush=True)
try:
    s = socket.create_connection((config.DEVICE_IP, config.DEVICE_PORT), timeout=5)
    s.close()
    print("OPEN ✓")
except Exception as e:
    print(f"FAILED ✗  ({e})")
    print("\n  Fix: Make sure your PC is on the 192.168.29.x network")
    print("       and the device is powered on.")
    raise SystemExit(1)

# Step 2 – ZK SDK connect
import device as dev
print(f"\n[2] ZK SDK connect …", end=" ", flush=True)
try:
    conn = dev.connect(config.DEVICE_IP, config.DEVICE_PORT)
    print("OK ✓")
except Exception as e:
    print(f"FAILED ✗\n  {e}")
    print("\n  Tip: If error mentions 'timeout', the device may be busy with")
    print("       its ADMS push. Wait 30s and try again.")
    raise SystemExit(1)

# Step 3 – Device info
print(f"\n[3] Device info:")
print(f"    Serial Number : {conn.get_serialnumber()}")
try:
    fw = conn.get_firmware_version()
    print(f"    Firmware      : {fw}")
except Exception:
    pass

# Step 4 – Users
print(f"\n[4] Enrolled users …")
users = conn.get_users()
print(f"    {len(users)} user(s) found")
for u in users[:15]:
    print(f"    uid={u.user_id:<5}  name={u.name}")
if len(users) > 15:
    print(f"    … and {len(users)-15} more")

# Step 5 – Attendance records
print(f"\n[5] Attendance records …")
records = conn.get_attendance()
print(f"    {len(records)} record(s) on device")
for r in records[-10:]:
    print(f"    uid={r.user_id:<5}  {r.timestamp}  punch_type={r.punch_type}")
if len(records) > 10:
    print(f"    (showing last 10)")

conn.disconnect()
print(f"\n[6] Disconnected cleanly ✓")
print("\n  Device is ready. You can now run: python main.py\n")
