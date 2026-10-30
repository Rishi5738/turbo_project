# ─────────────────────────────────────────────
#  Biometric Service – Configuration
# ─────────────────────────────────────────────
import os

# ── Device ────────────────────────────────────
DEVICE_IP   = os.getenv("BIO_DEVICE_IP",   "192.168.29.35")
DEVICE_PORT = int(os.getenv("BIO_DEVICE_PORT", 4370))
DEVICE_SN   = os.getenv("BIO_DEVICE_SN",   "NFZ8255100162")  # from Device Info screen

# ── Backend API ───────────────────────────────
# Railway URL or local XAMPP URL — set in .env
API_BASE_URL = os.getenv(
    "API_BASE_URL",
    "http://localhost/turboproject2/turboproject/api"   # local fallback
)
API_PUNCH_ENDPOINT = f"{API_BASE_URL}/biometric-punch.php"

# ── Polling ───────────────────────────────────
POLL_INTERVAL_SEC   = int(os.getenv("POLL_INTERVAL_SEC",   30))   # fetch new punches every N sec
RECONNECT_DELAY_SEC = int(os.getenv("RECONNECT_DELAY_SEC", 15))   # wait before retrying on error

# ── In/Out detection thresholds (minutes) ─────
# Two punches within this window on the same day → keep only first; beyond it → new punch.
DUPLICATE_WINDOW_MIN = int(os.getenv("DUPLICATE_WINDOW_MIN", 5))

# ── Logging ───────────────────────────────────
LOG_FILE = os.getenv("LOG_FILE", "biometric_service.log")
LOG_LEVEL = os.getenv("LOG_LEVEL", "INFO")
