# SmartDonation Semantic Matching Service (Python + Owlready2 + FastAPI)

An isolated semantic matching microservice that integrates the Protégé OWL ontology (`ontology/smart_donation.rdf`) and its original SWRL rule (`DonationNeedMatchingRule`) with the existing SmartDonation PHP/MySQL application.

---

## 1. Architecture

```text
Existing PHP App (SmartDonation_Integrated)
   │  includes/matching_client.php (HTTP/JSON with short timeouts & fallback)
   ▼
FastAPI Service (python_matching_service/app/main.py)
   ├─► Read-Only MySQL Layer (app/database.py via PyMySQL)
   ├─► OWL Ontology Loader (app/ontology_loader.py — isolated World per request)
   ├─► Validated Entity Mapper (app/ontology_mapper.py)
   ├─► SWRL Reasoner (app/swrl_reasoner.py — Owlready2 + Pellet)
   └─► Business Rules & Scoring Engine (app/semantic_matcher.py + app/matching_engine.py)
```

---

## 2. Preserved SWRL Rule

The original Protégé OWL file (`ontology/smart_donation.rdf`) is loaded **read-only** and kept completely unmodified, including the enabled SWRL rule **`DonationNeedMatchingRule`**:

```swrl
donation(?d) ^ need(?n) ^ hascategory(?d, ?c) ^ neededcategory(?n, ?c) ^ donationcity(?d, ?city) ^ needcity(?n, ?city) -> matchesneed(?d, ?n)
```

- **SWRL Inference vs. Python Business Scoring:**
  - `swrl_inferred` (`true`/`false`) strictly reflects whether Owlready2/Pellet inferred `matchesneed(d, n)` from the SWRL rule above.
  - Python separately evaluates business constraints (donation `available` & `quantity > 0`, exclusion of `Fulfillment:`/`Shadow:` rows, need `active` & `quantity_needed - quantity_fulfilled > 0`, `approved` organization verification, duplicate active request prevention) and computes a ranked `match_score` (0–100) + human-readable explanation.

---

## 3. Database-to-Ontology Mapping

- **Ontology IRI:** `http://www.semanticweb.org/loq/ontologies/2026/11/untitled-ontology-6`
- **Stable Individual IDs:** `donation_db_{id}`, `need_db_{id}`, `donor_db_{id}`, `org_db_{id}` inside an isolated `owlready2.World` per request (prevents duplicate individuals across repeated calls).
- **Categories (`categories.name`/`slug` -> `#category` individuals):**
  - `Clothing` -> `#clothing`, `Books` -> `#books`, `Furniture` -> `#furniture`, `Electronics` -> `#electronics`, `Toys` -> `#toys`, `Food Supplies` -> `#foodsupplies`, `School Supplies` -> `#schoolsupplies`, `Medical Supplies` -> `#medicalsupplies`, `Household Items` -> `#householditems`, `Baby Products` -> `#babyproducts`.
- **Conditions (`donations.condition_state` -> `#itemcondition`):**
  - `New` -> `#new`, `Like New` / `like_new` -> `#likenew`, `Good` / `good` -> `#good`, `Used — Fair` -> `#usedfair`. Unmapped values (e.g., numeric test strings) are flagged as warnings instead of guessed.
- **Urgency (`organization_needs.urgency` -> `#urgencylevel`):**
  - `Critical` -> `#critical`, `High` -> `#high`, `Moderate` -> `#moderate`.
- **City Normalization:** `.strip().lower()` when populating `donationcity` and `needcity` for exact SWRL matching (e.g., `"Cairo"` -> `"cairo"`), while keeping `"Cairo"` and `"Old Cairo"` distinct. MySQL records are never modified.

---

## 4. Setup & Running Locally (XAMPP + Python)

### Prerequisites
- **XAMPP** with **Apache** and **MySQL** running (`smart_donation` database imported).
- **Python 3.10+** and **Java (JRE/JDK 8+)** in `PATH` (required by Owlready2's Pellet reasoner).

### Install & Start Python Service
```powershell
cd "c:\Users\loq\Downloads\Smart Donation System\python_matching_service"
python -m venv .venv
.venv\Scripts\Activate.ps1
pip install -r requirements.txt
copy .env.example .env   # Adjust DB credentials if needed
uvicorn app.main:app --host 127.0.0.1 --port 8000
```

### Run Automated Tests
```powershell
cd "c:\Users\loq\Downloads\Smart Donation System\python_matching_service"
.venv\Scripts\pytest.exe -v
```

### Run Integrated PHP Working Copy with XAMPP
1. Copy `SmartDonation_Integrated/` into `C:\xampp\htdocs\SmartDonation_Integrated\` (leaving your original `C:\xampp\htdocs\Smart Donation System\` untouched), **or** run PHP's built-in server for testing:
   ```powershell
   php -S 127.0.0.1:8080 -t "c:\Users\loq\Downloads\Smart Donation System\SmartDonation_Integrated"
   ```
2. Open `http://localhost/SmartDonation_Integrated/` (or `http://127.0.0.1:8080/`).
3. If your Python service runs on another host/port, set `SMART_DONATION_MATCHING_API_URL` in Apache/PHP environment (defaults to `http://127.0.0.1:8000`).

---

## 5. API Endpoints

- `GET /health` — Verifies ontology loading, `DonationNeedMatchingRule` status, MySQL connectivity, and Java availability.
- `GET /matches/donation/{donation_id}?limit=10` — Returns ranked compatible organizational needs for a donation.
- `GET /matches/need/{need_id}?limit=10` — Returns ranked compatible available donations for an organizational need.
