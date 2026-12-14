"""High-level orchestration of DB read, ontology mapping, SWRL reasoning, and ranking."""

from typing import List, Optional, Tuple

from .database import DatabaseClient
from .ontology_loader import load_isolated_ontology
from .ontology_mapper import OntologyMapper
from .schemas import DonationMatchResponse, MatchResult, NeedMatchResponse
from .semantic_matcher import score_and_explain_match
from .swrl_reasoner import run_swrl_reasoner


class MatchingEngine:
    """Coordinates ontology-based semantic matching between donations and needs."""

    def __init__(self, db_client: Optional[DatabaseClient] = None):
        self.db = db_client or DatabaseClient()

    def match_for_donation(self, donation_id: int, limit: int = 10) -> Optional[DonationMatchResponse]:
        donation = self.db.fetch_donation_by_id(donation_id)
        if not donation:
            return None

        # Only match eligible donor-listed available donations with positive quantity
        eligible_needs = self.db.fetch_eligible_needs()
        if (
            donation.get("status") != "available"
            or int(donation.get("quantity") or 0) <= 0
            or str(donation.get("title") or "").startswith(("Fulfillment:", "Shadow:", "Shadow "))
            or donation.get("donor_role") != "donor"
            or donation.get("donor_status") != "active"
        ):
            return DonationMatchResponse(
                donation_id=donation_id,
                donation_title=str(donation.get("title") or ""),
                donation_status=str(donation.get("status") or ""),
                donation_quantity=int(donation.get("quantity") or 0),
                swrl_reasoner_used="Pellet (Owlready2)",
                swrl_rule_executed=False,
                swrl_error=None,
                total_candidates_evaluated=0,
                total_matches=0,
                mapping_warnings=["Donation is not eligible for matching (unavailable, zero quantity, or shadow record)."],
                matches=[],
            )

        world, onto = load_isolated_ontology()
        mapper = OntologyMapper(world, onto)

        don_ind, don_meta = mapper.map_donation(donation)
        need_entries = []
        for need_row in eligible_needs:
            need_ind, need_meta = mapper.map_need(need_row)
            need_entries.append((need_row, need_ind, need_meta))

        swrl_res = run_swrl_reasoner(world, onto)
        active_don_org = self.db.fetch_active_request_pairs()
        active_donor_need = self.db.fetch_active_donor_need_pairs()

        matches: List[MatchResult] = []
        for need_row, need_ind, need_meta in need_entries:
            is_swrl = (don_ind.name, need_ind.name) in swrl_res.inferred_pairs
            result = score_and_explain_match(
                onto=onto,
                don_row=donation,
                need_row=need_row,
                don_meta=don_meta,
                need_meta=need_meta,
                swrl_inferred=is_swrl,
                swrl_executed=swrl_res.executed,
                active_donation_org_pairs=active_don_org,
                active_donor_need_pairs=active_donor_need,
            )
            if result is not None:
                matches.append(result)

        # Rank by composite semantic compatibility score, with SWRL match and urgency as tie-breakers
        matches.sort(
            key=lambda m: (
                -m.match_score,
                0 if m.swrl_inferred else 1,
                m.urgency.priority_rank,
                -m.quantity_compatibility.fulfillable_quantity,
            )
        )
        limited = matches[:limit]

        return DonationMatchResponse(
            donation_id=donation_id,
            donation_title=str(donation.get("title") or ""),
            donation_status=str(donation.get("status") or ""),
            donation_quantity=int(donation.get("quantity") or 0),
            swrl_reasoner_used=swrl_res.reasoner_name,
            swrl_rule_executed=swrl_res.executed,
            swrl_error=swrl_res.error,
            total_candidates_evaluated=len(eligible_needs),
            total_matches=len(limited),
            mapping_warnings=mapper.warnings,
            matches=limited,
        )

    def match_for_need(self, need_id: int, limit: int = 10) -> Optional[NeedMatchResponse]:
        need = self.db.fetch_need_by_id(need_id)
        if not need:
            return None

        remaining = max(0, int(need.get("quantity_needed") or 0) - int(need.get("quantity_fulfilled") or 0))
        if (
            need.get("status") != "active"
            or remaining <= 0
            or need.get("verification_status") != "approved"
        ):
            return NeedMatchResponse(
                need_id=need_id,
                need_title=str(need.get("title") or ""),
                need_status=str(need.get("status") or ""),
                remaining_need=remaining,
                swrl_reasoner_used="Pellet (Owlready2)",
                swrl_rule_executed=False,
                swrl_error=None,
                total_candidates_evaluated=0,
                total_matches=0,
                mapping_warnings=["Need is not eligible for matching (closed, fulfilled, or unverified organization)."],
                matches=[],
            )

        eligible_donations = self.db.fetch_eligible_donations()
        world, onto = load_isolated_ontology()
        mapper = OntologyMapper(world, onto)

        need_ind, need_meta = mapper.map_need(need)
        don_entries = []
        for don_row in eligible_donations:
            don_ind, don_meta = mapper.map_donation(don_row)
            don_entries.append((don_row, don_ind, don_meta))

        swrl_res = run_swrl_reasoner(world, onto)
        active_don_org = self.db.fetch_active_request_pairs()
        active_donor_need = self.db.fetch_active_donor_need_pairs()

        matches: List[MatchResult] = []
        for don_row, don_ind, don_meta in don_entries:
            is_swrl = (don_ind.name, need_ind.name) in swrl_res.inferred_pairs
            result = score_and_explain_match(
                onto=onto,
                don_row=don_row,
                need_row=need,
                don_meta=don_meta,
                need_meta=need_meta,
                swrl_inferred=is_swrl,
                swrl_executed=swrl_res.executed,
                active_donation_org_pairs=active_don_org,
                active_donor_need_pairs=active_donor_need,
            )
            if result is not None:
                matches.append(result)

        matches.sort(
            key=lambda m: (
                -m.match_score,
                0 if m.swrl_inferred else 1,
                -m.quantity_compatibility.fulfillable_quantity,
            )
        )
        limited = matches[:limit]

        return NeedMatchResponse(
            need_id=need_id,
            need_title=str(need.get("title") or ""),
            need_status=str(need.get("status") or ""),
            remaining_need=remaining,
            swrl_reasoner_used=swrl_res.reasoner_name,
            swrl_rule_executed=swrl_res.executed,
            swrl_error=swrl_res.error,
            total_candidates_evaluated=len(eligible_donations),
            total_matches=len(limited),
            mapping_warnings=mapper.warnings,
            matches=limited,
        )
