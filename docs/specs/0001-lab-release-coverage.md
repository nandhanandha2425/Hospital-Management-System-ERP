# Lab release coverage

**Status**: Assumed

When the treating doctor is away, an administrator can assign one named doctor to cover patient release for a specific lab order. This is the access policy used for the implementation the owner requested. Hospital sign off on the policy remains open.

- The administrator finds an order by its number or from the list of orders awaiting release. The page shows order and staff identifiers without clinical results. The administrator may assign or revoke coverage within their own branches.
- A covering doctor must be active, hold the doctor role and the release permission, and belong to the order's branch. An administrator cannot assign themselves. Coverage starts when saved and expires after 24 hours. Assigning another doctor replaces the current assignment.
- The covering doctor's lab results inbox includes the assigned order while coverage is active. Release still requires the current approved result and is blocked during a pending correction. The treating doctor's existing path remains available.
- The order row is locked for assignment changes and for release authorization. Audit events record the administrator, the old and new covering doctor IDs, and the order branch. A release records the actual releasing doctor and whether they were covering the order.
