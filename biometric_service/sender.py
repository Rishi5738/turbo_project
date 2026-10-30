# ─────────────────────────────────────────────
#  Biometric Service – HTTP sender
#  Posts punch batches to the PHP backend API.
# ─────────────────────────────────────────────
import logging
import requests
from config import API_PUNCH_ENDPOINT

log = logging.getLogger(__name__)

SESSION = requests.Session()
SESSION.headers.update({"Content-Type": "application/json", "Accept": "application/json"})


def send_punch(punch: dict, device_sn: str) -> bool:
    """
    POST a single punch record to the backend.
    Returns True if accepted (200 / 201 / already-duplicate).
    """
    payload = {**punch, "deviceSn": device_sn}
    try:
        resp = SESSION.post(API_PUNCH_ENDPOINT, json=payload, timeout=10)
        data = resp.json()

        if resp.status_code in (200, 201):
            log.info(
                "Punch saved  user=%s  %s  %s",
                punch["bioUserId"], punch["direction"], punch["punchTime"]
            )
            return True

        if resp.status_code == 409 or data.get("status") == "duplicate":
            log.debug("Duplicate punch skipped  user=%s  %s", punch["bioUserId"], punch["punchTime"])
            return True   # not an error — already stored

        log.warning("Backend rejected punch  status=%s  body=%s", resp.status_code, data)
        return False

    except requests.RequestException as exc:
        log.error("Network error sending punch: %s", exc)
        return False
