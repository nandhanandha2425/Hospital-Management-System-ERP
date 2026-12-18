# Dispensing

Pharmacists open **Dispense queue** on the pharmacy dashboard. Search by UHID prefix or exact token. The oldest active prescriptions appear first, including partial handovers. The queue omits patient names and contact details. Signing fixes the prescription lines before a handover.

Review the prescribed directions, catalogue identity, remaining units and available batches. Map a free-text line to its active branch catalogue entry before dispensing. Mapping preserves the doctor's wording. Enter the quantity actually handed over on each selected line. When the dose or frequency cannot be converted to units, confirm a prescribed total of 1–999. The system audits mapping and manual totals. The existing calculator treats SOS as one dose per day for the duration when computing the maximum supply.

A prescription lock serializes handovers. Stock, ledger movements, batch-specific quantities and prices, and the dispensing audit commit together. The printable slip records that handover. Billing picks up the dispensing items separately. Returns and reversals are outside Phase 3.
