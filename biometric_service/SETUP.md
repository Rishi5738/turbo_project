# Biometric Service – Setup & Testing Guide

Connects to **ESSL X2008 / ZK-compatible Device 1** (192.168.1.201 : 4370),
reads punch logs, and posts them to the Turbo Group ERP backend.

---

## 1. Prerequisites

| Requirement | Check |
|---|---|
| Python 3.10+ | `python --version` |
| Device on same LAN as this PC | `ping 192.168.1.201` |
| XAMPP running (for local test) | http://localhost/turboproject2 loads |

---

## 2. Install Python packages

```cmd
cd D:\xampp\htdocs\turboproject2\biometric_service
pip install -r requirements.txt
```

---

## 3. Create your .env file

```cmd
copy .env.example .env
```

Open `.env` and set the right API_BASE_URL:

**For LOCAL testing (XAMPP on the same machine):**
```
API_BASE_URL=http://localhost/turboproject2/turboproject/api
```

**For RAILWAY (production):**
```
API_BASE_URL=https://YOUR-APP.up.railway.app/api
```

Leave the device settings as-is (192.168.1.201 : 4370).

---

## 4. Run the database migration

Open **phpMyAdmin → turboproject2 → SQL tab** and paste the contents of
`biometric_service/db_migration.sql`, then click **Go**.

This:
- Adds `bio_user_id` column to `employees`
- Creates `biometric_punches` and `biometric_devices` tables (if not already there)

---

## 5. Map employees to device user-ids

In phpMyAdmin, find each employee's device user-id (printed on the device
screen when you enrolled them), then run:

```sql
UPDATE employees SET bio_user_id = '1' WHERE id = 'EMP-C1-1';
UPDATE employees SET bio_user_id = '2' WHERE id = 'EMP-C1-2';
-- ... one line per employee
```

Without this mapping, punches are still saved but `empId` will be NULL.
Attendance reports will still show all punches — you just won't see the
employee name linked automatically.

---

## 6. Test the device connection

```cmd
cd D:\xampp\htdocs\turboproject2\biometric_service
python test_device.py
```

Expected output:
```
Connecting to 192.168.1.201:4370 …
  OK — SN: ABC123456
       Firmware: Ver 6.60 Sep 19 2019
Fetching users …
  12 user(s) enrolled
    uid=1  name=Ravi Kumar
    ...
Fetching attendance records …
  47 record(s) on device
```

If it fails with "Connection timed out": check the device IP, port, and that
your PC is on the same LAN subnet (192.168.1.x).

---

## 7. Test the PHP API endpoint

Start XAMPP first, then:

```cmd
cd D:\xampp\htdocs\turboproject2\biometric_service
python test_api.py
```

Expected output:
```
Test 1 – new punch:     HTTP 201  {'status': 'saved', 'id': '1', ...}
Test 2 – duplicate:     HTTP 409  {'status': 'duplicate'}
Test 3 – missing field: HTTP 400  {'error': 'Missing field: direction'}
```

---

## 8. Start the service

**Option A – Run in terminal (see live logs):**
```cmd
cd D:\xampp\htdocs\turboproject2\biometric_service
python main.py
```

**Option B – Double-click the batch file:**
`run_service.bat`

**Option C – Run as Windows Task Scheduler job (auto-start on boot):**
1. Open Task Scheduler → Create Basic Task
2. Trigger: "When the computer starts"
3. Action: Start a program
   - Program: `python`
   - Arguments: `main.py`
   - Start in: `D:\xampp\htdocs\turboproject2\biometric_service`

---

## 9. What the service does

```
Device (192.168.1.201)
       │
       │  ZK protocol (TCP 4370)
       ▼
  [Python main.py]
  • Reads ALL attendance records (read-only, never deletes)
  • Detects IN / OUT from punch_type field
  • Skips duplicates (same user + time already sent)
  • Re-detects direction by toggling if device field is blank
       │
       │  HTTP POST /api/biometric-punch.php
       ▼
  [PHP backend]
  • Inserts into biometric_punches (UNIQUE KEY prevents duplicates)
  • Links to employee via bio_user_id
  • Returns 201 (saved) or 409 (duplicate)
       │
       ▼
  [MySQL biometric_punches table]
  • Existing attendance UI reads from here
  • Real-time notifications fire to logged-in users
```

---

## 10. Logs

Live logs print to console AND to `biometric_service/biometric_service.log`.

To watch the log file:
```cmd
Get-Content -Path biometric_service.log -Wait -Tail 50
```

---

## 11. Switching to Railway (production)

1. Edit `.env`:
   ```
   API_BASE_URL=https://YOUR-APP.up.railway.app/api
   ```
2. Restart the service.
3. Run the same `db_migration.sql` on your Railway MySQL database.
4. The Python service runs on your local PC or office server and POSTs to Railway over the internet — no other changes needed.

---

## Troubleshooting

| Symptom | Fix |
|---|---|
| `ModuleNotFoundError: No module named 'zk'` | `pip install pyzk` |
| `Connection timed out` | Check device IP/port; ping the device |
| `HTTP 500` from PHP | Check XAMPP error log; run db_migration.sql |
| Punches saved but empId is NULL | Map employees: step 5 above |
| Duplicate punches appearing | UNIQUE KEY in DB prevents true duplicates; check if device clock drifts |
