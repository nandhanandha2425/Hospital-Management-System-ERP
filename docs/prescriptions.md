# Prescriptions

Doctors prescribe for their own encounters while the consultation is a draft. Each prescription contains one to twenty lines, either from the active branch medicine catalogue (name, strength and form are snapshotted) or free text. Editing replaces the lines. A cancellation requires a reason and remains available after signing. Pharmacists can view and print prescriptions but cannot write them. Access and changes are audited without clinical content in metadata.

The consultation integrator mounts `PrescriptionPanel` with `encounterId` and `editable`; routes are registered in `routes/prescriptions.php`.
