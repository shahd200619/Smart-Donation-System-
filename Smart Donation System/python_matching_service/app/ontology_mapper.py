"""Validated MySQL-to-OWL ontology entity mapping for SmartDonation."""

from datetime import date, datetime
import re
from typing import Any, Dict, List, Optional, Tuple

from .ontology_loader import ONTOLOGY_NS


CATEGORY_MAP: Dict[str, str] = {
    "clothing": "clothing",
    "books": "books",
    "furniture": "furniture",
    "electronics": "electronics",
    "toys": "toys",
    "food supplies": "foodsupplies",
    "food-supplies": "foodsupplies",
    "foodsupplies": "foodsupplies",
    "school supplies": "schoolsupplies",
    "school-supplies": "schoolsupplies",
    "schoolsupplies": "schoolsupplies",
    "medical supplies": "medicalsupplies",
    "medical-supplies": "medicalsupplies",
    "medicalsupplies": "medicalsupplies",
    "household items": "householditems",
    "household-items": "householditems",
    "householditems": "householditems",
    "baby products": "babyproducts",
    "baby-products": "babyproducts",
    "babyproducts": "babyproducts",
}

CONDITION_MAP: Dict[str, str] = {
    "new": "new",
    "like new": "likenew",
    "like_new": "likenew",
    "likenew": "likenew",
    "good": "good",
    "used — fair": "usedfair",
    "used - fair": "usedfair",
    "used – fair": "usedfair",
    "used fair": "usedfair",
    "used_fair": "usedfair",
    "usedfair": "usedfair",
}

URGENCY_MAP: Dict[str, str] = {
    "critical": "critical",
    "high": "high",
    "moderate": "moderate",
}


def _normalize_key(value: Optional[str]) -> str:
    if not value:
        return ""
    cleaned = re.sub(r"\s+", " ", str(value).strip().lower())
    return cleaned


def normalize_city(value: Optional[str]) -> Optional[str]:
    """Trim and lowercase city string for exact SWRL comparison without merging distinct cities."""
    if value is None:
        return None
    cleaned = re.sub(r"\s+", " ", str(value).strip().lower())
    return cleaned if cleaned else None


def map_category_name(name: Optional[str], slug: Optional[str] = None) -> Optional[str]:
    for candidate in (slug, name):
        key = _normalize_key(candidate)
        if key in CATEGORY_MAP:
            return CATEGORY_MAP[key]
    return None


def map_condition_state(condition: Optional[str]) -> Optional[str]:
    key = _normalize_key(condition)
    return CONDITION_MAP.get(key)


def map_urgency_level(urgency: Optional[str]) -> Optional[str]:
    key = _normalize_key(urgency)
    return URGENCY_MAP.get(key)


def _get_or_create_individual(onto, cls, ind_name: str):
    existing = onto[ind_name]
    if existing is not None:
        return existing
    return cls(ind_name)


class OntologyMapper:
    """Maps MySQL donation and need rows into an isolated Owlready2 ontology instance."""

    def __init__(self, world, onto):
        self.world = world
        self.onto = onto
        self.warnings: List[str] = []

    def _resolve_individual(self, name: Optional[str]):
        if not name:
            return None
        return self.onto[name]

    def map_donation(self, row: Dict[str, Any]) -> Tuple[Any, Dict[str, Any]]:
        """Populate a stable `donation_db_{id}` individual and return mapping metadata."""
        donation_id = int(row["id"])
        donor_id = int(row["donor_id"])

        ind_name = f"donation_db_{donation_id}"
        donor_ind_name = f"donor_db_{donor_id}"

        don_cls = self.onto.donation
        donor_cls = self.onto.donor

        don_ind = _get_or_create_individual(self.onto, don_cls, ind_name)
        donor_ind = _get_or_create_individual(self.onto, donor_cls, donor_ind_name)

        # Link donor -> donation via original `creatdonation` object property
        if don_ind not in donor_ind.creatdonation:
            donor_ind.creatdonation.append(don_ind)

        # Data properties (set cleanly without duplicates)
        don_ind.donationtitle = [str(row.get("title") or "").strip()]
        don_ind.donationdescription = [str(row.get("description") or "").strip()]
        don_ind.donationlocation = [str(row.get("location") or "").strip()]
        don_ind.donationquantity = [int(row.get("quantity") or 0)]

        norm_city = normalize_city(row.get("city"))
        if norm_city:
            don_ind.donationcity = [norm_city]
        else:
            don_ind.donationcity = []
            self.warnings.append(
                f"Donation #{donation_id} has missing/empty city; excluded from city equality in SWRL."
            )

        # Category mapping
        cat_ind_name = map_category_name(row.get("category_name"), row.get("category_slug"))
        cat_ind = self._resolve_individual(cat_ind_name)
        if cat_ind is not None:
            don_ind.hascategory = [cat_ind]
        else:
            don_ind.hascategory = []
            self.warnings.append(
                f"Donation #{donation_id} category '{row.get('category_name')}' (slug='{row.get('category_slug')}') could not be mapped to an ontology category individual."
            )

        # Condition mapping
        cond_ind_name = map_condition_state(row.get("condition_state"))
        cond_ind = self._resolve_individual(cond_ind_name)
        if cond_ind is not None:
            don_ind.hascondition = [cond_ind]
        else:
            don_ind.hascondition = []
            self.warnings.append(
                f"Donation #{donation_id} condition_state '{row.get('condition_state')}' could not be mapped to an ontology itemcondition individual."
            )

        meta = {
            "individual_name": ind_name,
            "individual_iri": f"{ONTOLOGY_NS}{ind_name}",
            "category_individual": cat_ind_name,
            "category_iri": f"{ONTOLOGY_NS}{cat_ind_name}" if cat_ind_name else None,
            "condition_individual": cond_ind_name,
            "condition_iri": f"{ONTOLOGY_NS}{cond_ind_name}" if cond_ind_name else None,
            "normalized_city": norm_city,
        }
        return don_ind, meta

    def map_need(self, row: Dict[str, Any]) -> Tuple[Any, Dict[str, Any]]:
        """Populate a stable `need_db_{id}` individual and return mapping metadata."""
        need_id = int(row["id"])
        org_id = int(row["org_id"])

        ind_name = f"need_db_{need_id}"
        org_ind_name = f"org_db_{org_id}"

        need_cls = self.onto.need
        org_cls = self.onto.organization

        need_ind = _get_or_create_individual(self.onto, need_cls, ind_name)
        org_ind = _get_or_create_individual(self.onto, org_cls, org_ind_name)

        if need_ind not in org_ind.publishesneed:
            org_ind.publishesneed.append(need_ind)

        need_ind.needtitle = [str(row.get("title") or "").strip()]
        need_ind.needdescription = [str(row.get("description") or "").strip()]
        need_ind.needlocation = [str(row.get("location") or "").strip()]
        need_ind.quantityneeded = [int(row.get("quantity_needed") or 0)]
        need_ind.quantityfulfilled = [int(row.get("quantity_fulfilled") or 0)]

        deadline_val = row.get("deadline")
        if isinstance(deadline_val, datetime):
            need_ind.needdeadline = [deadline_val]
        elif isinstance(deadline_val, date):
            need_ind.needdeadline = [datetime(deadline_val.year, deadline_val.month, deadline_val.day, 23, 59, 59)]
        else:
            need_ind.needdeadline = []

        norm_city = normalize_city(row.get("city"))
        if norm_city:
            need_ind.needcity = [norm_city]
        else:
            need_ind.needcity = []
            self.warnings.append(
                f"Need #{need_id} has missing/empty city; excluded from city equality in SWRL."
            )

        cat_ind_name = map_category_name(row.get("category_name"), row.get("category_slug"))
        cat_ind = self._resolve_individual(cat_ind_name)
        if cat_ind is not None:
            need_ind.neededcategory = [cat_ind]
        else:
            need_ind.neededcategory = []
            self.warnings.append(
                f"Need #{need_id} category '{row.get('category_name')}' (slug='{row.get('category_slug')}') could not be mapped to an ontology category individual."
            )

        urg_ind_name = map_urgency_level(row.get("urgency"))
        urg_ind = self._resolve_individual(urg_ind_name)
        if urg_ind is not None:
            need_ind.hasurgency = [urg_ind]
        else:
            need_ind.hasurgency = []
            self.warnings.append(
                f"Need #{need_id} urgency '{row.get('urgency')}' could not be mapped to an ontology urgencylevel individual."
            )

        meta = {
            "individual_name": ind_name,
            "individual_iri": f"{ONTOLOGY_NS}{ind_name}",
            "category_individual": cat_ind_name,
            "category_iri": f"{ONTOLOGY_NS}{cat_ind_name}" if cat_ind_name else None,
            "urgency_individual": urg_ind_name,
            "urgency_iri": f"{ONTOLOGY_NS}{urg_ind_name}" if urg_ind_name else None,
            "normalized_city": norm_city,
        }
        return need_ind, meta
