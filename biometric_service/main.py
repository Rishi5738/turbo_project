#!/usr/bin/env python3
# ─────────────────────────────────────────────
#  Biometric Service – main loop
#  Connects to ESSL X2008 / ZK device, polls
#  attendance records and posts them to the
#  Turbo Group ERP backend (Railway or local).
# ─────────────────────────────────────────────
import logging
import signal
import sys
import time
from datetime import datetime, timedelta

# Load .env before importing config
from dotenv import load_dotenv
load_dotenv()

import config
import device as dev
import sender

# ── Logging setup ─────────────────────────────
logging.basicConfig(
    level=getattr(logging, config.LOG_LEVEL, logging.INFO),
    format="%(asctime)s  %(levelname)-7s  %(name)s  %(message)s",
    handlers=[
        logging.StreamHandler(sys.stdout),
        logging.FileHandler(config.LOG_FILE, encoding="utf-8"),
    ],
)
log = logging.getLogger("main")

# ── Graceful shutdown ─────────────────────────
_running = True

def _handle_signal(sig, _frame):
    global _running
    log.info("Shutdown signal received (%s). Stopping…", sig)
    _running = False

signal.signal(signal.SIGINT,  _handle_signal)
signal.signal(signal.SIGTERM, _handle_signal)

# ── State ─────────────────────────────────────
# Tracks the highest punchTime we've already sent per user to detect new punches.
# { bioUserId: { 'time': datetime, 'direction': 'in'|'out' } }
sent_state: dict = {}


def _is_new_punch(punch: dict) -> bool:
    """
    Return True only if this punch is newer than the last sent punch for this user
    AND not within the duplicate-suppression window.
    """
    uid = punch["bioUserId"]
    pt  = datetime.strptime(punch["punchTime"], "%Y-%m-%d %H:%M:%S")
    prev = sent_state.get(uid)

    if prev is None:
        return True  # first punch ever seen for this user

    last_time = prev["time"]
    if pt <= last_time:
        return False  # older or equal — already sent

    # Within duplicate window: same direction within N minutes → suppress
    if (pt - last_time) < timedelta(minutes=config.DUPLICATE_WINDOW_MIN):
        if punch["direction"] == prev["direction"]:
            log.debug("Suppressed near-duplicate  user=%s  %s", uid, punch["punchTime"])
            return False

    return True


def _mark_sent(punch: dict):
    uid = punch["bioUserId"]
    pt  = datetime.strptime(punch["punchTime"], "%Y-%m-%d %H:%M:%S")
    prev = sent_state.get(uid)
    if prev is None or pt > prev["time"]:
        sent_state[uid] = {"time": pt, "direction": punch["direction"]}


def _process_punches(punches: list[dict], device_sn: str):
    # Sort ascending so we process oldest first
    punches.sort(key=lambda p: p["punchTime"])

    new_count = 0
    for punch in punches:
        if not _is_new_punch(punch):
            continue
        if sender.send_punch(punch, device_sn):
            _mark_sent(punch)
            new_count += 1

    if new_count:
        log.info("Sent %d new punch(es) to backend", new_count)
    else:
        log.debug("No new punches this poll")


# ── Main loop ─────────────────────────────────
def run():
    log.info("═══ Biometric Service starting ═══")
    log.info("Device  %s:%s", config.DEVICE_IP, config.DEVICE_PORT)
    log.info("API     %s", config.API_PUNCH_ENDPOINT)

    device_sn = config.DEVICE_SN  # may be empty; filled after first connect

    while _running:
        conn = None
        try:
            log.info("Connecting to device…")
            conn = dev.connect(config.DEVICE_IP, config.DEVICE_PORT)
            device_sn = conn.get_serialnumber() or device_sn
            log.info("Device SN: %s", device_sn)

            # Keep polling while connected
            while _running:
                try:
                    punches = dev.fetch_punches(conn, sent_state)
                    _process_punches(punches, device_sn)
                except Exception as exc:
                    log.error("Error during poll: %s — reconnecting", exc)
                    break

                # Sleep in small slices so SIGINT is responsive
                for _ in range(config.POLL_INTERVAL_SEC):
                    if not _running:
                        break
                    time.sleep(1)

        except Exception as exc:
            log.error("Connection failed: %s", exc)

        finally:
            if conn:
                try:
                    conn.disconnect()
                    log.info("Disconnected from device")
                except Exception:
                    pass

        if _running:
            log.info("Reconnecting in %ds…", config.RECONNECT_DELAY_SEC)
            for _ in range(config.RECONNECT_DELAY_SEC):
                if not _running:
                    break
                time.sleep(1)

    log.info("Biometric service stopped.")


if __name__ == "__main__":
    run()
