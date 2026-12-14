"""Tests for DB-to-ontology mapping validation, edge cases, and Python scoring."""

from app.ontology_loader import load_isolated_ontology
from app.ontology_mapper import (
    OntologyMapper,
    map_category_name,
    map_condition_state,
    map_urgency_level,
    normalize_city,
)
from app.semantic_matcher import (
    evaluate_city_compatibility,
    evaluate_quantity_compatibility,
    score_and_explain_match,
)


def test_mapping_tables_and_invalid_values():
    assert map_category_name("Clothing", "clothing") == "clothing"
    assert map_category_name("Food Supplies", "food-supplies") == "foodsupplies"
    assert map_category_name("Baby Products", "baby-products") == "babyproducts"
    assert map_category_name("Unknown Category", "unknown") is None

    assert map_condition_state("New") == "new"
    assert map_condition_state("like_new") == "likenew"
    assert map_condition_state("Like New") == "likenew"
    assert map_condition_state("Used — Fair") == "usedfair"
    assert map_condition_state("20") is None

    assert map_urgency_level("Critical") == "critical"
    assert map_urgency_level("HIGH") == "high"
    assert map_urgency_level("") is None

    assert normalize_city("  Cairo ") == "cairo"
    assert normalize_city("Old Cairo") == "old cairo"
    assert normalize_city("   ") is None


def test_quantity_compatibility_cases():
    full = evaluate_quantity_compatibility({"quantity": 10}, {"quantity_needed": 15, "quantity_fulfilled": 5})
    assert full.compatible is True
    assert full.remaining_need == 10
    assert full.fulfillment_mode == "full"
    assert full.fulfillable_quantity == 10

    partial = evaluate_quantity_compatibility({"quantity": 4}, {"quantity_needed": 15, "quantity_fulfilled": 5})
    assert partial.compatible is True
    assert partial.fulfillment_mode == "partial"
    assert partial.fulfillable_quantity == 4

    excess = evaluate_quantity_compatibility({"quantity": 30}, {"quantity_needed": 15, "quantity_fulfilled": 5})
    assert excess.compatible is True
    assert excess.fulfillment_mode == "excess"
    assert excess.fulfillable_quantity == 10

    fulfilled = evaluate_quantity_compatibility({"quantity": 5}, {"quantity_needed": 10, "quantity_fulfilled": 10})
    assert fulfilled.compatible is False
    assert fulfilled.fulfillment_mode == "unavailable"

    zero_don = evaluate_quantity_compatibility({"quantity": 0}, {"quantity_needed": 10, "quantity_fulfilled": 0})
    assert zero_don.compatible is False


def test_city_and_scoring_business_rules():
    world, onto = load_isolated_ontology()
    mapper = OntologyMapper(world, onto)

    don_row = {
        "id": 1,
        "donor_id": 2,
        "donor_role": "donor",
        "donor_status": "active",
        "status": "available",
        "title": "Winter Coats",
        "description": "Warm",
        "condition_state": "Like New",
        "quantity": 10,
        "location": "Nasr City",
        "city": "Cairo",
        "category_name": "Clothing",
        "category_slug": "clothing",
    }
    need_incompatible_cat = {
        "id": 2,
        "org_id": 1,
        "verification_status": "approved",
        "status": "active",
        "title": "Laptops",
        "description": "Lab",
        "urgency": "Critical",
        "quantity_needed": 10,
        "quantity_fulfilled": 0,
        "location": "Cairo",
        "city": "Cairo",
        "category_name": "Electronics",
        "category_slug": "electronics",
    }
    need_different_city = {
        "id": 3,
        "org_id": 1,
        "verification_status": "approved",
        "status": "active",
        "title": "Winter Jackets",
        "description": "Warm",
        "urgency": "Critical",
        "quantity_needed": 10,
        "quantity_fulfilled": 0,
        "location": "Smouha",
        "city": "Alexandria",
        "category_name": "Clothing",
        "category_slug": "clothing",
    }
    need_missing_city = {
        "id": 4,
        "org_id": 1,
        "verification_status": "approved",
        "status": "active",
        "title": "Emergency Coats",
        "description": "Warm",
        "urgency": "High",
        "quantity_needed": 10,
        "quantity_fulfilled": 0,
        "location": "",
        "city": "",
        "category_name": "Clothing",
        "category_slug": "clothing",
    }

    _, don_meta = mapper.map_donation(don_row)
    _, n2_meta = mapper.map_need(need_incompatible_cat)
    _, n3_meta = mapper.map_need(need_different_city)
    _, n4_meta = mapper.map_need(need_missing_city)

    assert (
        score_and_explain_match(
            onto, don_row, need_incompatible_cat, don_meta, n2_meta, False, True, set(), set()
        )
        is None
    )

    m_diff = score_and_explain_match(
        onto, don_row, need_different_city, don_meta, n3_meta, False, True, set(), set()
    )
    assert m_diff is not None
    assert m_diff.city_match.match_type == "different_city"
    assert m_diff.swrl_inferred is False

    m_miss = score_and_explain_match(
        onto, don_row, need_missing_city, don_meta, n4_meta, False, True, set(), set()
    )
    assert m_miss is not None
    assert m_miss.city_match.match_type == "missing_location"

    # Duplicate active request must prevent match recommendation
    m_dup = score_and_explain_match(
        onto, don_row, need_different_city, don_meta, n3_meta, False, True, {(1, 1)}, set()
    )
    assert m_dup is None

    # City helper check
    c_info = evaluate_city_compatibility(don_meta, n4_meta, don_row, need_missing_city)
    assert c_info.match_type == "missing_location"


def test_weighted_scoring_examples_and_breakdown():
    world, onto = load_isolated_ontology()
    mapper = OntologyMapper(world, onto)

    def make_don(did, title, city="Giza", qty=10, cond="Good", desc="Warm winter outerwear"):
        row = {
            "id": did,
            "donor_id": 2,
            "donor_role": "donor",
            "donor_status": "active",
            "status": "available",
            "title": title,
            "description": desc,
            "condition_state": cond,
            "quantity": qty,
            "location": city,
            "city": city,
            "category_name": "Clothing",
            "category_slug": "clothing",
        }
        _, meta = mapper.map_donation(row)
        return row, meta

    need_coats = {
        "id": 100,
        "org_id": 1,
        "verification_status": "approved",
        "status": "active",
        "title": "Winter Coats",
        "description": "Warm winter coats for families",
        "urgency": "High",
        "quantity_needed": 10,
        "quantity_fulfilled": 0,
        "location": "Giza",
        "city": "Giza",
        "category_name": "Clothing",
        "category_slug": "clothing",
    }
    _, n_meta = mapper.map_need(need_coats)

    d_exact, m_exact = make_don(501, "Winter Coats", city="Giza", qty=10, cond="Good")
    d_jacket, m_jacket = make_don(502, "Winter Jackets", city="Giza", qty=10, cond="Good")
    d_sweater, m_sweater = make_don(503, "Sweaters", city="Giza", qty=10, cond="Good")
    d_books, m_books = make_don(504, "School Books", city="Giza", qty=10, cond="Good", desc="Notebooks and reading guides")
    d_cairo, m_cairo = make_don(505, "Winter Coats", city="Cairo", qty=10, cond="Good")
    d_partial, m_partial = make_don(506, "Winter Coats", city="Giza", qty=3, cond="Good")
    d_nodesc, m_nodesc = make_don(507, "Winter Coats", city="Giza", qty=10, cond="Good", desc="")
    d_badcond, m_badcond = make_don(508, "Winter Coats", city="Giza", qty=10, cond="20")
    d_nocity, m_nocity = make_don(509, "Winter Coats", city="", qty=10, cond="Good")

    res_exact = score_and_explain_match(onto, d_exact, need_coats, m_exact, n_meta, True, True, set(), set())
    res_jacket = score_and_explain_match(onto, d_jacket, need_coats, m_jacket, n_meta, True, True, set(), set())
    res_sweater = score_and_explain_match(onto, d_sweater, need_coats, m_sweater, n_meta, True, True, set(), set())
    res_books = score_and_explain_match(onto, d_books, need_coats, m_books, n_meta, True, True, set(), set())
    res_cairo = score_and_explain_match(onto, d_cairo, need_coats, m_cairo, n_meta, False, True, set(), set())
    res_partial = score_and_explain_match(onto, d_partial, need_coats, m_partial, n_meta, True, True, set(), set())
    res_nodesc = score_and_explain_match(onto, d_nodesc, need_coats, m_nodesc, n_meta, True, True, set(), set())
    res_badcond = score_and_explain_match(onto, d_badcond, need_coats, m_badcond, n_meta, True, True, set(), set())
    res_nocity = score_and_explain_match(onto, d_nocity, need_coats, m_nocity, n_meta, False, True, set(), set())

    # Ordering & expected tiers
    assert res_exact.match_score >= 90.0
    assert res_exact.score_breakdown.title_similarity_ratio == 1.0
    assert res_exact.match_score > res_jacket.match_score > res_sweater.match_score > res_books.match_score
    assert res_books.score_breakdown.title_similarity_ratio <= 0.10

    # Location comparison
    assert res_exact.score_breakdown.location_score == 20.0
    assert res_cairo.score_breakdown.location_score == 4.0
    assert res_exact.match_score > res_cairo.match_score

    # Partial vs full quantity
    assert res_exact.score_breakdown.quantity_score == 12.0
    assert res_partial.score_breakdown.quantity_score < 12.0
    assert res_exact.match_score > res_partial.match_score

    # Missing description is handled neutrally without severe penalty
    assert res_nodesc.score_breakdown.description_status == "neutral_missing"
    assert res_nodesc.score_breakdown.description_similarity_score == 6.0
    assert res_nodesc.match_score >= 85.0

    # Invalid condition & missing location handled safely
    assert res_badcond.condition_compatibility.is_mapped is False
    assert res_badcond.score_breakdown.condition_score == 2.4
    assert res_nocity.city_match.match_type == "missing_location"
    assert res_nocity.score_breakdown.location_score == 8.0

    # Mathematical consistency across breakdown
    for r in (res_exact, res_jacket, res_sweater, res_books, res_cairo, res_partial, res_nodesc, res_badcond, res_nocity):
        sb = r.score_breakdown
        total = round(
            sb.category_score
            + sb.title_similarity_score
            + sb.description_similarity_score
            + sb.location_score
            + sb.quantity_score
            + sb.condition_score
            + sb.urgency_score,
            2,
        )
        assert total == r.match_score == sb.final_score
        assert 0.0 <= r.match_score <= 100.0

