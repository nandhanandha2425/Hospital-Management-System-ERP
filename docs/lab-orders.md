# Lab orders and sample tracking

Doctors order 1–30 distinct active tests from the encounter branch during their own draft consultation. An order stores its priority, optional clinical note, and a snapshot of each test's code, name and specimen. A doctor with cancellation permission can cancel an ordered item with a reason, including after signing.

Nurses and technicians open the lab worklist from their dashboards. Within each stage, urgent items come first, then the oldest item ID. Technicians see the UHID, age and sex. Dashboard totals count open items across the technician's active branches.

Collection assigns a new accession using the hospital-local day and branch counter. After 9999 collections in a branch on the same local day, collection returns a validation error and leaves the item ordered. A technician can receive a collected sample or reject it with a process reason. Rejection clears the active accession and returns the item for collection. The rejection audit event retains the old accession. Use process reasons without patient identifiers or clinical details.

The encounter order feed and worklist use the read audit events `lab.order.viewed` and `lab.worklist.viewed`. All mutations and their audit records share a transaction.
