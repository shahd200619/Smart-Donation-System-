"""Semantic compatibility evaluation & transparent Python scoring logic.

Clearly separates:
1. Actual SWRL inference (`matchesneed` from Pellet).
2. Ontology subclass / individual category evaluation.
3. Python business-rule validation (availability, active status, remaining qty, verified org).
4. Transparent 7-factor weighted scoring (0-100) with explicit ScoreBreakdown:
   - Category compatibility (15 pts)
   - Title similarity (30 pts)
   - Description similarity (10 pts; neutral baseline when missing)
   - Location compatibility (20 pts)
   - Quantity compatibility (12 pts)
   - Condition compatibility (6 pts)
   - Urgency relevance (7 pts)
"""

from difflib import SequenceMatcher
import re
from typing import Any, Dict, List, Optional, Set, Tuple

from .schemas import (
    CategoryMatchInfo,
    CityMatchInfo,
    ConditionCompatibilityInfo,
    MatchResult,
    QuantityCompatibilityInfo,
    ScoreBreakdown,
    UrgencyInfo,
)


CONDITION_WEIGHTS: Dict[str, float] = {
    "new": 1.0,
    "likenew": 0.95,
    "good": 0.85,
    "usedfair": 0.65,
}

CONDITION_LABELS: Dict[str, str] = {
    "new": "New",
    "likenew": "Like New",
    "good": "Good",
    "usedfair": "Used — Fair",
}

URGENCY_SCORES: Dict[str, Tuple[int, float]] = {
    "critical": (1, 7.0),
    "high": (2, 5.5),
    "moderate": (3, 4.0),
}

URGENCY_LABELS: Dict[str, str] = {
    "critical": "Critical",
    "high": "High",
    "moderate": "Moderate",
}

STOPWORDS: Set[str] = {
    "a", "an", "the", "and", "or", "for", "of", "in", "on", "to", "with",
    "set", "pack", "box", "boxes", "item", "items", "unit", "units",
    "needed", "need", "fulfillment", "shadow", "size", "men", "women",
}

# Domain synonym clusters -> canonical concept token
SYNONYM_GROUPS: List[Tuple[str, Set[str]]] = [
    ("outerwear_coat", {"coat", "jacket", "parka", "overcoat", "windbreaker", "blazer"}),
    ("knitwear_top", {"sweater", "pullover", "jumper", "cardigan", "hoodie", "sweatshirt"}),
    ("bedding_blanket", {"blanket", "quilt", "comforter", "duvet", "bedding"}),
    ("shirt_top", {"shirt", "tshirt", "tee", "blouse", "top"}),
    ("pants_bottom", {"pant", "trouser", "jean", "short"}),
    ("footwear", {"shoe", "boot", "sneaker", "sandal"}),
    ("reading_book", {"book", "storybook", "textbook", "novel", "encyclopedia", "guide"}),
    ("school_bag", {"backpack", "bag", "satchel", "rucksack"}),
    ("stationery", {"stationery", "notebook", "pencil", "pen", "geometry"}),
    ("computer", {"laptop", "notebook", "computer", "pc", "desktop", "monitor", "tablet"}),
    ("furniture_seat", {"chair", "sofa", "couch", "bench", "stool"}),
    ("furniture_table", {"table", "desk", "dining"}),
    ("baby_bed", {"crib", "cot", "cradle", "playpen"}),
    ("baby_transport", {"stroller", "pram", "carriage"}),
    ("food_grain", {"rice", "pasta", "grain", "lentil", "pulse", "grocery", "pantry", "food"}),
    ("medical_aid", {"wheelchair", "cane", "walker", "crutch", "firstaid", "medical"}),
    ("appliance_heater", {"heater", "kettle", "iron", "appliance", "cookware"}),
]

TOKEN_TO_CONCEPT: Dict[str, str] = {
    tok: concept
    for concept, tokens in SYNONYM_GROUPS
    for tok in tokens
}


def _singularize(token: str) -> str:
    if len(token) > 4 and token.endswith("ies"):
        return token[:-3] + "y"
    if len(token) > 4 and token.endswith("es") and not token.endswith(("ses", "shoes")):
        return token[:-2]
    if len(token) > 3 and token.endswith("s") and not token.endswith("ss"):
        return token[:-1]
    return token


def _clean_text(text: Optional[str]) -> str:
    if not text:
        return ""
    cleaned = re.sub(r"^(fulfillment|shadow)\s*:\s*", "", str(text).strip(), flags=re.IGNORECASE)
    cleaned = re.sub(r"[^a-z0-9\s]", " ", cleaned.lower())
    return re.sub(r"\s+", " ", cleaned).strip()


def _tokenize(text: Optional[str]) -> List[str]:
    cleaned = _clean_text(text)
    if not cleaned:
        return []
    tokens = []
    for raw in cleaned.split():
        norm = _singularize(raw)
        if norm and norm not in STOPWORDS:
            tokens.append(norm)
    return tokens


def compute_text_similarity(text_a: Optional[str], text_b: Optional[str]) -> float:
    """Compute semantic text similarity in [0.0, 1.0] combining exact tokens,
    domain synonym concepts, and normalized character sequence matching.
    """
    clean_a = _clean_text(text_a)
    clean_b = _clean_text(text_b)
    if not clean_a or not clean_b:
        return 0.0
    if clean_a == clean_b:
        return 1.0

    toks_a = set(_tokenize(text_a))
    toks_b = set(_tokenize(text_b))
    if not toks_a or not toks_b:
        return round(SequenceMatcher(None, clean_a, clean_b).ratio(), 4)

    if toks_a == toks_b:
        return 0.98

    # Exact token overlap
    exact_matches = toks_a & toks_b

    # Semantic concept overlap for remaining non-exact tokens
    rem_a = toks_a - exact_matches
    rem_b = toks_b - exact_matches
    concepts_a = {TOKEN_TO_CONCEPT[t] for t in rem_a if t in TOKEN_TO_CONCEPT}
    concepts_b = {TOKEN_TO_CONCEPT[t] for t in rem_b if t in TOKEN_TO_CONCEPT}
    shared_concepts = concepts_a & concepts_b

    # Soft semantic credit (0.70 per shared synonym concept pair)
    matched_units = float(len(exact_matches)) + 0.70 * float(len(shared_concepts))
    union_size = float(len(toks_a | toks_b) - len(shared_concepts))
    token_semantic_sim = min(1.0, matched_units / max(1.0, union_size))

    seq_sim = SequenceMatcher(None, " ".join(sorted(toks_a)), " ".join(sorted(toks_b))).ratio()

    if matched_units == 0.0:
        # Unrelated titles (e.g. "School Books" vs "Winter Coats") stay very low
        return round(min(0.10, 0.25 * seq_sim), 4)

    blended = 0.85 * token_semantic_sim + 0.15 * seq_sim
    return round(min(1.0, max(0.0, blended)), 4)


def evaluate_category_compatibility(
    onto,
    don_meta: Dict[str, Any],
    need_meta: Dict[str, Any],
    don_row: Dict[str, Any],
    need_row: Dict[str, Any],
) -> CategoryMatchInfo:
    """Evaluate category compatibility using ontology individuals and class hierarchy."""
    d_cat_name = don_meta.get("category_individual")
    n_cat_name = need_meta.get("category_individual")

    if not d_cat_name or not n_cat_name:
        return CategoryMatchInfo(
            compatible=False,
            match_type="unmapped",
            donation_category_name=don_row.get("category_name"),
            need_category_name=need_row.get("category_name"),
            donation_category_iri=don_meta.get("category_iri"),
            need_category_iri=need_meta.get("category_iri"),
        )

    if d_cat_name == n_cat_name:
        return CategoryMatchInfo(
            compatible=True,
            match_type="exact_individual",
            donation_category_name=don_row.get("category_name"),
            need_category_name=need_row.get("category_name"),
            donation_category_iri=don_meta.get("category_iri"),
            need_category_iri=need_meta.get("category_iri"),
        )

    # Check OWL class/subclass hierarchy if category individuals belong to distinct subclasses
    d_ind = onto[d_cat_name]
    n_ind = onto[n_cat_name]
    if d_ind is not None and n_ind is not None:
        d_types = set()
        for cls in getattr(d_ind, "is_a", []):
            if hasattr(cls, "ancestors"):
                d_types.update(cls.ancestors())
        n_direct_types = {
            cls for cls in getattr(n_ind, "is_a", []) if cls != onto.category and hasattr(cls, "ancestors")
        }
        if n_direct_types and (d_types & n_direct_types):
            return CategoryMatchInfo(
                compatible=True,
                match_type="subclass",
                donation_category_name=don_row.get("category_name"),
                need_category_name=need_row.get("category_name"),
                donation_category_iri=don_meta.get("category_iri"),
                need_category_iri=need_meta.get("category_iri"),
            )

    return CategoryMatchInfo(
        compatible=False,
        match_type="incompatible",
        donation_category_name=don_row.get("category_name"),
        need_category_name=need_row.get("category_name"),
        donation_category_iri=don_meta.get("category_iri"),
        need_category_iri=need_meta.get("category_iri"),
    )


def evaluate_city_compatibility(
    don_meta: Dict[str, Any],
    need_meta: Dict[str, Any],
    don_row: Dict[str, Any],
    need_row: Dict[str, Any],
) -> CityMatchInfo:
    """Compare cities cleanly: exact_city, different_city, or missing_location."""
    d_norm = don_meta.get("normalized_city")
    n_norm = need_meta.get("normalized_city")

    if not d_norm or not n_norm:
        return CityMatchInfo(
            compatible=False,
            match_type="missing_location",
            donation_city=don_row.get("city"),
            need_city=need_row.get("city"),
            normalized_donation_city=d_norm,
            normalized_need_city=n_norm,
        )

    if d_norm == n_norm:
        return CityMatchInfo(
            compatible=True,
            match_type="exact_city",
            donation_city=don_row.get("city"),
            need_city=need_row.get("city"),
            normalized_donation_city=d_norm,
            normalized_need_city=n_norm,
        )

    return CityMatchInfo(
        compatible=False,
        match_type="different_city",
        donation_city=don_row.get("city"),
        need_city=need_row.get("city"),
        normalized_donation_city=d_norm,
        normalized_need_city=n_norm,
    )


def evaluate_quantity_compatibility(
    don_row: Dict[str, Any], need_row: Dict[str, Any]
) -> QuantityCompatibilityInfo:
    don_qty = int(don_row.get("quantity") or 0)
    needed = int(need_row.get("quantity_needed") or 0)
    fulfilled = int(need_row.get("quantity_fulfilled") or 0)
    remaining = max(0, needed - fulfilled)

    if don_qty <= 0 or remaining <= 0:
        return QuantityCompatibilityInfo(
            compatible=False,
            donation_quantity=don_qty,
            need_quantity_needed=needed,
            need_quantity_fulfilled=fulfilled,
            remaining_need=remaining,
            fulfillable_quantity=0,
            fulfillment_mode="unavailable",
        )

    fulfillable = min(don_qty, remaining)
    if don_qty == remaining:
        mode = "full"
    elif don_qty > remaining:
        mode = "excess"
    else:
        mode = "partial"

    return QuantityCompatibilityInfo(
        compatible=True,
        donation_quantity=don_qty,
        need_quantity_needed=needed,
        need_quantity_fulfilled=fulfilled,
        remaining_need=remaining,
        fulfillable_quantity=fulfillable,
        fulfillment_mode=mode,
    )


def evaluate_condition(don_meta: Dict[str, Any], don_row: Dict[str, Any]) -> ConditionCompatibilityInfo:
    cond_ind = don_meta.get("condition_individual")
    if cond_ind and cond_ind in CONDITION_WEIGHTS:
        return ConditionCompatibilityInfo(
            compatible=True,
            raw_condition=don_row.get("condition_state"),
            ontology_condition_iri=don_meta.get("condition_iri"),
            ontology_condition_label=CONDITION_LABELS[cond_ind],
            is_mapped=True,
            quality_weight=CONDITION_WEIGHTS[cond_ind],
        )

    return ConditionCompatibilityInfo(
        compatible=False,
        raw_condition=don_row.get("condition_state"),
        ontology_condition_iri=None,
        ontology_condition_label=None,
        is_mapped=False,
        quality_weight=0.0,
    )


def evaluate_urgency(need_meta: Dict[str, Any], need_row: Dict[str, Any]) -> UrgencyInfo:
    urg_ind = need_meta.get("urgency_individual")
    if urg_ind and urg_ind in URGENCY_SCORES:
        rank, _ = URGENCY_SCORES[urg_ind]
        return UrgencyInfo(
            raw_urgency=need_row.get("urgency"),
            ontology_urgency_iri=need_meta.get("urgency_iri"),
            ontology_urgency_label=URGENCY_LABELS[urg_ind],
            is_mapped=True,
            priority_rank=rank,
        )

    return UrgencyInfo(
        raw_urgency=need_row.get("urgency"),
        ontology_urgency_iri=None,
        ontology_urgency_label=None,
        is_mapped=False,
        priority_rank=4,
    )


def score_and_explain_match(
    onto,
    don_row: Dict[str, Any],
    need_row: Dict[str, Any],
    don_meta: Dict[str, Any],
    need_meta: Dict[str, Any],
    swrl_inferred: bool,
    swrl_executed: bool,
    active_donation_org_pairs: Set[Tuple[int, int]],
    active_donor_need_pairs: Set[Tuple[int, int]],
) -> Optional[MatchResult]:
    """Evaluate semantic compatibility, business rules, and transparent 100-pt scoring."""
    cat_info = evaluate_category_compatibility(onto, don_meta, need_meta, don_row, need_row)
    if not cat_info.compatible:
        return None

    city_info = evaluate_city_compatibility(don_meta, need_meta, don_row, need_row)
    qty_info = evaluate_quantity_compatibility(don_row, need_row)
    cond_info = evaluate_condition(don_meta, don_row)
    urg_info = evaluate_urgency(need_meta, need_row)

    donation_id = int(don_row["id"])
    need_id = int(need_row["id"])
    donor_id = int(don_row["donor_id"])
    org_id = int(need_row["org_id"])

    active_request_exists = (
        (donation_id, org_id) in active_donation_org_pairs
        or (donor_id, need_id) in active_donor_need_pairs
    )

    is_don_valid = (
        don_row.get("status") == "available"
        and int(don_row.get("quantity") or 0) > 0
        and don_row.get("donor_role") == "donor"
        and don_row.get("donor_status") == "active"
    )
    is_need_valid = (
        need_row.get("status") == "active"
        and qty_info.remaining_need > 0
        and need_row.get("verification_status") == "approved"
    )
    business_rules_passed = bool(
        is_don_valid and is_need_valid and qty_info.compatible and not active_request_exists
    )
    if not business_rules_passed:
        return None

    reasons: List[str] = []

    # 1. Category (15.0 pts max)
    if cat_info.match_type == "exact_individual":
        category_score = 15.0
        reasons.append(f"Ontology category match: {cat_info.donation_category_name} (#{don_meta.get('category_individual')})")
    else:
        category_score = 13.0
        reasons.append(f"Ontology subclass category compatibility: {cat_info.donation_category_name} -> {cat_info.need_category_name}")

    # 2. Title similarity (30.0 pts max)
    title_ratio = compute_text_similarity(don_row.get("title"), need_row.get("title"))
    title_score = round(30.0 * title_ratio, 2)
    if title_ratio >= 0.85:
        reasons.append(f"Strong title match ({int(round(title_ratio * 100))}%)")
    elif title_ratio >= 0.45:
        reasons.append(f"Moderate semantic title match ({int(round(title_ratio * 100))}%)")
    else:
        reasons.append(f"Low title similarity ({int(round(title_ratio * 100))}%) within same category")

    # 3. Description similarity (10.0 pts max; neutral 6.0 if optional description missing)
    don_desc = _clean_text(don_row.get("description"))
    need_desc = _clean_text(need_row.get("description"))
    if not don_desc or not need_desc:
        desc_status = "neutral_missing"
        desc_ratio = 0.60
        desc_score = 6.0
        reasons.append("Description optional/missing (neutral score)")
    else:
        desc_status = "compared"
        desc_ratio = compute_text_similarity(don_desc, need_desc)
        desc_score = round(10.0 * desc_ratio, 2)
        if desc_ratio >= 0.5:
            reasons.append(f"Description relevance ({int(round(desc_ratio * 100))}%)")

    # 4. Location compatibility (20.0 pts max)
    if city_info.match_type == "exact_city":
        location_score = 20.0
        reasons.append(f"Exact city match ({city_info.donation_city})")
    elif city_info.match_type == "missing_location":
        location_score = 8.0
        reasons.append("Missing city on donation or need (neutral-low location score)")
    else:
        d_norm = city_info.normalized_donation_city or ""
        n_norm = city_info.normalized_need_city or ""
        if d_norm and n_norm and (d_norm in n_norm or n_norm in d_norm):
            location_score = 10.0
            reasons.append(
                f"Regional area overlap ({city_info.donation_city} vs {city_info.need_city}; distinct for SWRL)"
            )
        else:
            location_score = 4.0
            reasons.append(
                f"Different city (Donation: {city_info.donation_city or 'N/A'} vs Need: {city_info.need_city or 'N/A'})"
            )

    # 5. Quantity coverage (12.0 pts max)
    coverage_ratio = min(1.0, qty_info.fulfillable_quantity / max(1, qty_info.remaining_need))
    if qty_info.fulfillment_mode == "full":
        quantity_score = 12.0
        reasons.append(f"Exact quantity match ({qty_info.donation_quantity} of {qty_info.remaining_need} needed)")
    elif qty_info.fulfillment_mode == "excess":
        quantity_score = 11.5
        reasons.append(
            f"Can fully cover remaining need ({qty_info.remaining_need} units needed; {qty_info.donation_quantity} available)"
        )
    else:
        quantity_score = round(4.0 + 8.0 * coverage_ratio, 2)
        reasons.append(
            f"Partial fulfillment ({qty_info.fulfillable_quantity} of {qty_info.remaining_need} remaining units)"
        )

    # 6. Item condition (6.0 pts max)
    if cond_info.is_mapped:
        condition_score = round(6.0 * cond_info.quality_weight, 2)
        reasons.append(f"Condition: {cond_info.ontology_condition_label}")
    else:
        condition_score = 2.4
        reasons.append(f"Unmapped condition value: '{cond_info.raw_condition}' (neutral-low score)")

    # 7. Urgency relevance (7.0 pts max)
    urg_ind = need_meta.get("urgency_individual")
    if urg_ind in URGENCY_SCORES:
        _, urgency_score = URGENCY_SCORES[urg_ind]
        reasons.append(f"Need urgency: {urg_info.ontology_urgency_label}")
    else:
        urgency_score = 3.0
        reasons.append("Need urgency is unmapped/unspecified (neutral-low score)")

    final_score = round(
        min(
            100.0,
            max(
                0.0,
                category_score
                + title_score
                + desc_score
                + location_score
                + quantity_score
                + condition_score
                + urgency_score,
            ),
        ),
        2,
    )

    if swrl_inferred:
        reasons.insert(0, "SWRL rule DonationNeedMatchingRule inferred matchesneed(d, n)")

    swrl_exec_status = (
        "inferred_by_swrl"
        if (swrl_executed and swrl_inferred)
        else ("executed_not_matched" if swrl_executed else "reasoner_failed")
    )

    deadline_str = str(need_row["deadline"]) if need_row.get("deadline") is not None else None

    breakdown = ScoreBreakdown(
        category_score=category_score,
        title_similarity_score=title_score,
        title_similarity_ratio=title_ratio,
        description_similarity_score=desc_score,
        description_similarity_ratio=desc_ratio,
        description_status=desc_status,
        location_score=location_score,
        quantity_score=quantity_score,
        condition_score=condition_score,
        urgency_score=urgency_score,
        final_score=final_score,
    )

    return MatchResult(
        donation_id=donation_id,
        need_id=need_id,
        donation_title=str(don_row.get("title") or ""),
        need_title=str(need_row.get("title") or ""),
        donor_id=donor_id,
        donor_name=don_row.get("donor_name"),
        org_id=org_id,
        org_name=need_row.get("org_name"),
        org_city=need_row.get("org_city"),
        donation_location=don_row.get("location"),
        need_location=need_row.get("location"),
        need_deadline=deadline_str,
        swrl_inferred=swrl_inferred,
        swrl_execution_status=swrl_exec_status,
        business_rules_passed=business_rules_passed,
        active_request_exists=active_request_exists,
        category_match=cat_info,
        city_match=city_info,
        quantity_compatibility=qty_info,
        condition_compatibility=cond_info,
        urgency=urg_info,
        match_score=final_score,
        score_breakdown=breakdown,
        explanation="; ".join(reasons),
        explanation_reasons=reasons,
    )
