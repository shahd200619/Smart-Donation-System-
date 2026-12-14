"""Read-only OWL ontology loader using Owlready2 isolated Worlds."""

from dataclasses import dataclass
from pathlib import Path
from typing import Any, Dict, List, Optional
import owlready2
from owlready2 import World

from .config import get_settings


ONTOLOGY_IRI = "http://www.semanticweb.org/loq/ontologies/2026/11/untitled-ontology-6"
ONTOLOGY_NS = f"{ONTOLOGY_IRI}#"
SWRL_RULE_LABEL = "DonationNeedMatchingRule"


@dataclass
class OntologyInspection:
    ontology_iri: str
    classes: List[str]
    object_properties: List[str]
    data_properties: List[str]
    individuals: List[str]
    swrl_rules: List[Dict[str, Any]]


def load_isolated_ontology(ontology_path: Optional[Path] = None):
    """Load the original OWL/RDF ontology into a fresh isolated Owlready2 World.

    Using a fresh World per reasoning/inspection run guarantees:
    1. The original smart_donation.rdf file on disk is never modified.
    2. Repeated API calls never leak or duplicate dynamic DB individuals.
    """
    settings = get_settings()
    owl_path = Path(ontology_path or settings.resolved_ontology_path).resolve()
    if not owl_path.exists():
        raise FileNotFoundError(f"Ontology file not found at: {owl_path}")

    world = World()
    onto = world.get_ontology(str(owl_path)).load()
    return world, onto


def inspect_ontology(ontology_path: Optional[Path] = None) -> OntologyInspection:
    """Extract classes, properties, individuals, and SWRL rules from the OWL file."""
    world, onto = load_isolated_ontology(ontology_path)

    classes = sorted(cls.name for cls in onto.classes())
    object_properties = sorted(prop.name for prop in onto.object_properties())
    data_properties = sorted(prop.name for prop in onto.data_properties())
    individuals = sorted(ind.name for ind in onto.individuals())

    rules_info: List[Dict[str, Any]] = []
    for rule in onto.rules():
        label = ""
        if hasattr(rule, "label") and rule.label:
            label = str(rule.label[0])
        enabled = None
        # Check swrla:isRuleEnabled annotation if present in RDF graph
        is_rule_enabled_prop = world.get("http://swrl.stanford.edu/ontologies/3.3/swrla.owl#isRuleEnabled")
        if is_rule_enabled_prop is not None:
            vals = is_rule_enabled_prop[rule]
            if vals:
                enabled = bool(vals[0])
        rules_info.append(
            {
                "label": label or str(rule),
                "enabled": enabled,
                "rule_str": str(rule),
            }
        )

    return OntologyInspection(
        ontology_iri=str(onto.base_iri).rstrip("#"),
        classes=classes,
        object_properties=object_properties,
        data_properties=data_properties,
        individuals=individuals,
        swrl_rules=rules_info,
    )
