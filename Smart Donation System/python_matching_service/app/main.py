"""FastAPI entrypoint for SmartDonation Semantic Matching Service."""

import logging
from fastapi import FastAPI, HTTPException, Path, Query

from .config import get_settings
from .database import DatabaseClient
from .matching_engine import MatchingEngine
from .ontology_loader import SWRL_RULE_LABEL, inspect_ontology
from .schemas import DonationMatchResponse, HealthResponse, NeedMatchResponse
from .swrl_reasoner import check_java_available

settings = get_settings()
logging.basicConfig(
    level=getattr(logging, settings.log_level.upper(), logging.INFO),
    format="%(asctime)s [%(levelname)s] %(name)s: %(message)s",
)
logger = logging.getLogger("smartdonation.matching")

app = FastAPI(
    title="SmartDonation Semantic Matching API",
    description="Ontology-based semantic matching service integrating Protégé OWL/SWRL reasoning with SmartDonation MySQL data.",
    version="1.0.0",
)


@app.get("/health", response_model=HealthResponse)
def health_check():
    ontology_loaded = False
    ontology_iri = None
    swrl_present = False
    swrl_enabled = False
    db_ok = False
    details = []

    try:
        info = inspect_ontology()
        ontology_loaded = True
        ontology_iri = info.ontology_iri
        for rule in info.swrl_rules:
            if rule["label"] == SWRL_RULE_LABEL:
                swrl_present = True
                swrl_enabled = bool(rule["enabled"])
    except Exception as exc:
        logger.error("Ontology check failed: %s", exc)
        details.append(f"Ontology error: {exc}")

    try:
        db_ok = DatabaseClient().test_connection()
    except Exception as exc:
        logger.error("Database check failed: %s", exc)
        details.append(f"Database error: {exc}")

    java_ok = check_java_available()
    status = "ok" if (ontology_loaded and swrl_present and db_ok and java_ok) else "degraded"
    return HealthResponse(
        status=status,
        ontology_loaded=ontology_loaded,
        ontology_iri=ontology_iri,
        swrl_rule_present=swrl_present,
        swrl_rule_enabled=swrl_enabled,
        database_connected=db_ok,
        java_available=java_ok,
        detail="; ".join(details) if details else None,
    )


@app.get("/matches/donation/{donation_id}", response_model=DonationMatchResponse)
def get_matches_for_donation(
    donation_id: int = Path(..., gt=0, description="MySQL donations.id"),
    limit: int = Query(10, ge=1, le=50, description="Maximum number of ranked matches to return"),
):
    try:
        engine = MatchingEngine()
        result = engine.match_for_donation(donation_id=donation_id, limit=limit)
    except Exception as exc:
        logger.exception("Error computing matches for donation #%s", donation_id)
        raise HTTPException(status_code=500, detail="Semantic matching service error") from exc

    if result is None:
        raise HTTPException(status_code=404, detail=f"Donation #{donation_id} not found")
    return result


@app.get("/matches/need/{need_id}", response_model=NeedMatchResponse)
def get_matches_for_need(
    need_id: int = Path(..., gt=0, description="MySQL organization_needs.id"),
    limit: int = Query(10, ge=1, le=50, description="Maximum number of ranked matches to return"),
):
    try:
        engine = MatchingEngine()
        result = engine.match_for_need(need_id=need_id, limit=limit)
    except Exception as exc:
        logger.exception("Error computing matches for need #%s", need_id)
        raise HTTPException(status_code=500, detail="Semantic matching service error") from exc

    if result is None:
        raise HTTPException(status_code=404, detail=f"Need #{need_id} not found")
    return result
