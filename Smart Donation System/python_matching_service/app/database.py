"""Read-only MySQL database access layer for SmartDonation."""

from contextlib import contextmanager
from typing import Any, Dict, List, Optional, Set, Tuple
import pymysql
from pymysql.cursors import DictCursor

from .config import Settings, get_settings


class DatabaseClient:
    """Parameterized read-only MySQL client using PyMySQL."""

    def __init__(self, settings: Optional[Settings] = None):
        self.settings = settings or get_settings()

    @contextmanager
    def connection(self):
        conn = pymysql.connect(
            host=self.settings.db_host,
            port=self.settings.db_port,
            user=self.settings.db_user,
            password=self.settings.db_password,
            database=self.settings.db_name,
            charset=self.settings.db_charset,
            cursorclass=DictCursor,
            connect_timeout=5,
            read_timeout=10,
            autocommit=True,
        )
        try:
            yield conn
        finally:
            conn.close()

    def test_connection(self) -> bool:
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute("SELECT 1 AS ok")
                row = cur.fetchone()
                return bool(row and row.get("ok") == 1)

    def fetch_donation_by_id(self, donation_id: int) -> Optional[Dict[str, Any]]:
        sql = """
            SELECT d.id, d.donor_id, d.category_id, d.org_id, d.title, d.description,
                   d.condition_state, d.quantity, d.location, d.city, d.status, d.created_at,
                   c.name AS category_name, c.slug AS category_slug,
                   u.name AS donor_name, u.role AS donor_role, u.status AS donor_status
            FROM donations d
            JOIN categories c ON d.category_id = c.id
            JOIN users u ON d.donor_id = u.id
            WHERE d.id = %s
            LIMIT 1
        """
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql, (donation_id,))
                return cur.fetchone()

    def fetch_eligible_donations(self) -> List[Dict[str, Any]]:
        """Fetch genuine donor-listed available donations (excluding shadow/fulfillment rows)."""
        sql = """
            SELECT d.id, d.donor_id, d.category_id, d.org_id, d.title, d.description,
                   d.condition_state, d.quantity, d.location, d.city, d.status, d.created_at,
                   c.name AS category_name, c.slug AS category_slug,
                   u.name AS donor_name, u.role AS donor_role, u.status AS donor_status
            FROM donations d
            JOIN categories c ON d.category_id = c.id
            JOIN users u ON d.donor_id = u.id
            WHERE d.status = 'available'
              AND d.quantity > 0
              AND u.role = 'donor'
              AND u.status = 'active'
              AND c.is_active = 1
              AND NOT EXISTS (
                  SELECT 1 FROM donation_requests dr
                  WHERE dr.donation_id = d.id AND dr.need_id IS NOT NULL
              )
              AND d.title NOT LIKE 'Fulfillment:%%'
              AND d.title NOT LIKE 'Shadow:%%'
              AND d.title NOT LIKE 'Shadow %%'
            ORDER BY d.created_at DESC
        """
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql)
                return list(cur.fetchall())

    def fetch_need_by_id(self, need_id: int) -> Optional[Dict[str, Any]]:
        sql = """
            SELECT n.id, n.org_id, n.category_id, n.title, n.description,
                   n.urgency, n.quantity_needed, n.quantity_fulfilled,
                   n.location, n.city, n.deadline, n.status, n.created_at,
                   c.name AS category_name, c.slug AS category_slug,
                   o.org_name, o.city AS org_city, o.verification_status
            FROM organization_needs n
            JOIN categories c ON n.category_id = c.id
            JOIN organizations o ON n.org_id = o.id
            WHERE n.id = %s
            LIMIT 1
        """
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql, (need_id,))
                return cur.fetchone()

    def fetch_eligible_needs(self) -> List[Dict[str, Any]]:
        """Fetch active, unfulfilled needs belonging to verified/approved organizations."""
        sql = """
            SELECT n.id, n.org_id, n.category_id, n.title, n.description,
                   n.urgency, n.quantity_needed, n.quantity_fulfilled,
                   n.location, n.city, n.deadline, n.status, n.created_at,
                   c.name AS category_name, c.slug AS category_slug,
                   o.org_name, o.city AS org_city, o.verification_status
            FROM organization_needs n
            JOIN categories c ON n.category_id = c.id
            JOIN organizations o ON n.org_id = o.id
            WHERE n.status = 'active'
              AND n.quantity_fulfilled < n.quantity_needed
              AND o.verification_status = 'approved'
              AND c.is_active = 1
            ORDER BY
                CASE n.urgency
                    WHEN 'Critical' THEN 1
                    WHEN 'High' THEN 2
                    WHEN 'Moderate' THEN 3
                    ELSE 4
                END,
                n.created_at DESC
        """
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql)
                return list(cur.fetchall())

    def fetch_active_request_pairs(self) -> Set[Tuple[int, int]]:
        """Return (donation_id, org_id) and (donor_id, need_id) pairs with active requests."""
        sql = """
            SELECT donation_id, need_id, org_id, donor_id
            FROM donation_requests
            WHERE status IN ('pending', 'accepted', 'in_transit')
        """
        active_donation_org: Set[Tuple[int, int]] = set()
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql)
                for row in cur.fetchall():
                    if row.get("donation_id") and row.get("org_id"):
                        active_donation_org.add((int(row["donation_id"]), int(row["org_id"])))
        return active_donation_org

    def fetch_active_donor_need_pairs(self) -> Set[Tuple[int, int]]:
        """Return (donor_id, need_id) pairs where donor already has a pending/active fulfillment request."""
        sql = """
            SELECT donor_id, need_id
            FROM donation_requests
            WHERE need_id IS NOT NULL
              AND status IN ('pending', 'accepted', 'in_transit')
        """
        pairs: Set[Tuple[int, int]] = set()
        with self.connection() as conn:
            with conn.cursor() as cur:
                cur.execute(sql)
                for row in cur.fetchall():
                    pairs.add((int(row["donor_id"]), int(row["need_id"])))
        return pairs
