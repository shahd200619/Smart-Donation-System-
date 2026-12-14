"""Pydantic schemas for SmartDonation Semantic Matching API."""

from typing import List, Optional
from pydantic import BaseModel, Field


class CategoryMatchInfo(BaseModel):
    compatible: bool
    match_type: str  # "exact_individual", "subclass", "incompatible", "unmapped"
    donation_category_name: Optional[str] = None
    need_category_name: Optional[str] = None
    donation_category_iri: Optional[str] = None
    need_category_iri: Optional[str] = None


class CityMatchInfo(BaseModel):
    compatible: bool
    match_type: str  # "exact_city", "different_city", "missing_location"
    donation_city: Optional[str] = None
    need_city: Optional[str] = None
    normalized_donation_city: Optional[str] = None
    normalized_need_city: Optional[str] = None


class QuantityCompatibilityInfo(BaseModel):
    compatible: bool
    donation_quantity: int
    need_quantity_needed: int
    need_quantity_fulfilled: int
    remaining_need: int
    fulfillable_quantity: int
    fulfillment_mode: str  # "full", "partial", "excess", "unavailable"


class ConditionCompatibilityInfo(BaseModel):
    compatible: bool
    raw_condition: Optional[str] = None
    ontology_condition_iri: Optional[str] = None
    ontology_condition_label: Optional[str] = None
    is_mapped: bool
    quality_weight: float


class UrgencyInfo(BaseModel):
    raw_urgency: Optional[str] = None
    ontology_urgency_iri: Optional[str] = None
    ontology_urgency_label: Optional[str] = None
    is_mapped: bool
    priority_rank: int


class ScoreBreakdown(BaseModel):
    category_score: float
    category_max: float = 15.0
    title_similarity_score: float
    title_similarity_max: float = 30.0
    title_similarity_ratio: float
    description_similarity_score: float
    description_similarity_max: float = 10.0
    description_similarity_ratio: float
    description_status: str  # "compared" or "neutral_missing"
    location_score: float
    location_max: float = 20.0
    quantity_score: float
    quantity_max: float = 12.0
    condition_score: float
    condition_max: float = 6.0
    urgency_score: float
    urgency_max: float = 7.0
    final_score: float


class MatchResult(BaseModel):
    donation_id: int
    need_id: int
    donation_title: str
    need_title: str
    donor_id: int
    donor_name: Optional[str] = None
    org_id: int
    org_name: Optional[str] = None
    org_city: Optional[str] = None
    donation_location: Optional[str] = None
    need_location: Optional[str] = None
    need_deadline: Optional[str] = None

    # Clearly separated SWRL inference vs Python business rules & score
    swrl_inferred: bool = Field(
        ...,
        description="True ONLY when Owlready2/Pellet executed the original SWRL rule and inferred matchesneed(d, n).",
    )
    swrl_rule_name: str = "DonationNeedMatchingRule"
    swrl_execution_status: str

    business_rules_passed: bool
    active_request_exists: bool = False

    category_match: CategoryMatchInfo
    city_match: CityMatchInfo
    quantity_compatibility: QuantityCompatibilityInfo
    condition_compatibility: ConditionCompatibilityInfo
    urgency: UrgencyInfo

    match_score: float = Field(
        ...,
        description="Python heuristic ranking score (0-100), strictly separate from SWRL boolean inference.",
    )
    score_breakdown: ScoreBreakdown
    explanation: str
    explanation_reasons: List[str] = Field(default_factory=list)


class DonationMatchResponse(BaseModel):
    source_type: str = "donation"
    donation_id: int
    donation_title: str
    donation_status: str
    donation_quantity: int
    swrl_reasoner_used: str
    swrl_rule_executed: bool
    swrl_error: Optional[str] = None
    total_candidates_evaluated: int
    total_matches: int
    mapping_warnings: List[str] = Field(default_factory=list)
    matches: List[MatchResult] = Field(default_factory=list)


class NeedMatchResponse(BaseModel):
    source_type: str = "need"
    need_id: int
    need_title: str
    need_status: str
    remaining_need: int
    swrl_reasoner_used: str
    swrl_rule_executed: bool
    swrl_error: Optional[str] = None
    total_candidates_evaluated: int
    total_matches: int
    mapping_warnings: List[str] = Field(default_factory=list)
    matches: List[MatchResult] = Field(default_factory=list)


class HealthResponse(BaseModel):
    status: str
    ontology_loaded: bool
    ontology_iri: Optional[str] = None
    swrl_rule_present: bool
    swrl_rule_enabled: bool
    database_connected: bool
    java_available: bool
    detail: Optional[str] = None
