"""Integration tests against live MySQL smart_donation database and FastAPI endpoints."""

from fastapi.testclient import TestClient

from app.database import DatabaseClient
from app.main import app


client = TestClient(app)


def test_health_endpoint():
    resp = client.get("/health")
    assert resp.status_code == 200
    data = resp.json()
    assert data["status"] == "ok"
    assert data["ontology_loaded"] is True
    assert data["swrl_rule_present"] is True
    assert data["swrl_rule_enabled"] is True
    assert data["database_connected"] is True
    assert data["java_available"] is True


def test_real_donation_matching_endpoint():
    db = DatabaseClient()
    donations = db.fetch_eligible_donations()
    assert len(donations) > 0, "Expected eligible donations in smart_donation DB"

    donation_id = int(donations[0]["id"])
    resp = client.get(f"/matches/donation/{donation_id}")
    assert resp.status_code == 200
    payload = resp.json()
    assert payload["donation_id"] == donation_id
    assert payload["swrl_rule_executed"] is True


def test_real_need_matching_endpoint():
    db = DatabaseClient()
    needs = db.fetch_eligible_needs()
    assert len(needs) > 0, "Expected eligible needs in smart_donation DB"

    need_id = int(needs[0]["id"])
    resp = client.get(f"/matches/need/{need_id}")
    assert resp.status_code == 200
    payload = resp.json()
    assert payload["need_id"] == need_id
    assert payload["swrl_rule_executed"] is True


def test_not_found_and_validation():
    assert client.get("/matches/donation/99999999").status_code == 404
    assert client.get("/matches/need/99999999").status_code == 404
    assert client.get("/matches/donation/0").status_code == 422
