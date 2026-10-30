# ─────────────────────────────────────────────
#  Biometric Service – ZK / ESSL device layer
#  Device: ESSL x2008  SN: NFZ8255100162
#  IP: 192.168.29.35   Port: 4370   CommKey: 0
#  Read-only: never calls delete_attendance()
# ─────────────────────────────────────────────
import logging
from zk import ZK, const

log = logging.getLogger(__name__)

# Map ZK punch_type values → 'in' / 'out'
# 0 = Check-In, 1 = Check-Out, 4 = OT-In, 5 = OT-Out
_DIRECTION_MAP = {
    0: "in",
    1: "out",
    2: "in",   # Break-Out
    3: "out",
    4: "in",   # OT-In
    5: "out",  # OT-Out
}


def _guess_direction(record, previous_punch_dir: str | None) -> str:
    """
    Primary: use the device's own punch_type.
    Fallback: toggle from the last known direction for this user.
    """
    d = _DIRECTION_MAP.get(getattr(record, "punch_type", None))
    if d is not None:
        return d
    return "out" if previous_punch_dir == "in" else "in"


def connect(ip: str, port: int, timeout: int = 15):
    """
    Connect to an ESSL x2008 / ZK device.
    - password=0   → Comm Key on device is 0
    - force_udp=False → use TCP (device has TCP COMM.Port 4370)
    - ommit_ping=True → skip ICMP ping (works even if ICMP is blocked)
    Returns an open ZK connection; caller must call conn.disconnect().
    """
    zk = ZK(
        ip,
        port=port,
        timeout=timeout,
        password=0,        # Comm Key = 0 (from PC Connection screen)
        force_udp=False,   # TCP mode
        ommit_ping=True,   # skip ping — device may not respond to ICMP
    )
    conn = zk.connect()
    sn = conn.get_serialnumber()
    log.info("Connected  IP=%s:%s  SN=%s", ip, port, sn)
    return conn


def fetch_punches(conn, last_punch_per_user: dict) -> list[dict]:
    """
    Pull all attendance records from the device (read-only).
    Returns list of dicts ready to POST to the backend.

    last_punch_per_user: { bioUserId: { 'direction': 'in'|'out', 'time': datetime } }
      — maintained by the caller across polls for direction-toggle logic.
    """
    records = conn.get_attendance()
    if not records:
        return []

    punches = []
    for r in records:
        uid = str(r.user_id)
        prev = last_punch_per_user.get(uid)
        prev_dir = prev["direction"] if prev else None
        direction = _guess_direction(r, prev_dir)

        punches.append({
            "bioUserId":  uid,
            "punchTime":  r.timestamp.strftime("%Y-%m-%d %H:%M:%S"),
            "verifyMode": getattr(r, "status", None),
            "inOutState": getattr(r, "punch_type", None),
            "direction":  direction,
        })

    log.debug("Fetched %d attendance record(s) from device", len(records))
    return punches
