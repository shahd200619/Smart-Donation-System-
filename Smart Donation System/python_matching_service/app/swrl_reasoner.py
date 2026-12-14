"""SWRL reasoner execution wrapper using Owlready2 + Pellet."""

from dataclasses import dataclass
import logging
import shutil
import subprocess
from typing import Dict, Set, Tuple
import owlready2

logger = logging.getLogger(__name__)


@dataclass
class SWRLReasoningResult:
    reasoner_name: str
    executed: bool
    inferred_pairs: Set[Tuple[str, str]]  # (donation_ind_name, need_ind_name)
    error: str | None = None


def check_java_available() -> bool:
    """Return True if Java runtime is available for Pellet/HermiT."""
    if shutil.which("java") is None:
        return False
    try:
        proc = subprocess.run(
            ["java", "-version"],
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            timeout=5,
            check=False,
        )
        return proc.returncode == 0
    except Exception:
        return False


def run_swrl_reasoner(world, onto) -> SWRLReasoningResult:
    """Execute the ontology's enabled SWRL rule(s) using Pellet via Owlready2.

    Does NOT silently fabricate SWRL matches if Pellet fails; instead reports
    `executed=False` and `error` accurately so the caller can distinguish
    true SWRL reasoning from Python business scoring.
    """
    inferred_pairs: Set[Tuple[str, str]] = set()
    try:
        with onto:
            owlready2.sync_reasoner_pellet(
                world,
                infer_property_values=True,
                infer_data_property_values=True,
                debug=0,
            )

        for don_ind in onto.donation.instances():
            matched_needs = getattr(don_ind, "matchesneed", [])
            for need_ind in matched_needs:
                inferred_pairs.add((don_ind.name, need_ind.name))

        return SWRLReasoningResult(
            reasoner_name="Pellet (Owlready2)",
            executed=True,
            inferred_pairs=inferred_pairs,
            error=None,
        )
    except Exception as exc:
        logger.exception("Pellet SWRL reasoning failed: %s", exc)
        return SWRLReasoningResult(
            reasoner_name="Pellet (Owlready2)",
            executed=False,
            inferred_pairs=set(),
            error=str(exc),
        )
