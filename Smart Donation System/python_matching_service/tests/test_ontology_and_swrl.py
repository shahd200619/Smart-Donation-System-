"""Tests for OWL ontology loading, inspection, and Pellet SWRL rule execution."""

from app.ontology_loader import (
    ONTOLOGY_IRI,
    SWRL_RULE_LABEL,
    inspect_ontology,
    load_isolated_ontology,
)
from app.ontology_mapper import OntologyMapper
from app.swrl_reasoner import check_java_available, run_swrl_reasoner


def test_ontology_loads_with_expected_schema():
    info = inspect_ontology()
    assert info.ontology_iri == ONTOLOGY_IRI

    expected_classes = {
        "category",
        "donation",
        "donationrequest",
        "donor",
        "itemcondition",
        "need",
        "organization",
        "urgencylevel",
        "user",
    }
    assert expected_classes.issubset(set(info.classes))

    expected_obj_props = {
        "creatdonation",
        "forneed",
        "hascategory",
        "hascondition",
        "hasrequest",
        "hasurgency",
        "matchesneed",
        "neededcategory",
        "publishesneed",
        "receivedby",
        "requestsdonation",
        "submittedby",
    }
    assert expected_obj_props.issubset(set(info.object_properties))

    expected_data_props = {
        "donationcity",
        "donationdescription",
        "donationlocation",
        "donationquantity",
        "donationtitle",
        "needcity",
        "needdeadline",
        "needdescription",
        "needlocation",
        "needtitle",
        "quantityfulfilled",
        "quantityneeded",
        "requestedquantity",
        "requeststatus",
    }
    assert expected_data_props.issubset(set(info.data_properties))


def test_original_swrl_rule_present_and_enabled():
    info = inspect_ontology()
    matching_rules = [r for r in info.swrl_rules if r["label"] == SWRL_RULE_LABEL]
    assert len(matching_rules) == 1
    assert matching_rules[0]["enabled"] is True


def test_pellet_executes_swrl_on_sample_individuals():
    assert check_java_available(), "Java runtime is required for Pellet SWRL execution"
    world, onto = load_isolated_ontology()
    res = run_swrl_reasoner(world, onto)

    assert res.executed is True, f"SWRL execution failed: {res.error}"
    assert ("donation_1", "need_1") in res.inferred_pairs


def test_swrl_distinguishes_cairo_and_old_cairo_and_avoids_duplicates():
    world, onto = load_isolated_ontology()
    mapper = OntologyMapper(world, onto)

    don_row = {
        "id": 9001,
        "donor_id": 8001,
        "title": "Test Coats",
        "description": "Warm coats",
        "condition_state": "Like New",
        "quantity": 10,
        "location": "Nasr City",
        "city": "  Cairo ",
        "category_name": "Clothing",
        "category_slug": "clothing",
    }
    need_cairo = {
        "id": 9101,
        "org_id": 7001,
        "title": "Need in Cairo",
        "description": "Winter coats",
        "urgency": "Critical",
        "quantity_needed": 20,
        "quantity_fulfilled": 5,
        "location": "Downtown",
        "city": "cairo",
        "deadline": None,
        "category_name": "Clothing",
        "category_slug": "clothing",
    }
    need_old_cairo = {
        "id": 9102,
        "org_id": 7002,
        "title": "Need in Old Cairo",
        "description": "Winter coats",
        "urgency": "High",
        "quantity_needed": 20,
        "quantity_fulfilled": 5,
        "location": "Mar Girgis",
        "city": "Old Cairo",
        "deadline": None,
        "category_name": "Clothing",
        "category_slug": "clothing",
    }

    # Mapping twice must not duplicate individuals
    d1, _ = mapper.map_donation(don_row)
    d2, _ = mapper.map_donation(don_row)
    assert d1 is d2
    assert len([i for i in onto.donation.instances() if i.name == "donation_db_9001"]) == 1

    mapper.map_need(need_cairo)
    mapper.map_need(need_old_cairo)

    res = run_swrl_reasoner(world, onto)
    assert res.executed is True
    assert ("donation_db_9001", "need_db_9101") in res.inferred_pairs
    assert ("donation_db_9001", "need_db_9102") not in res.inferred_pairs
