> v0.1.1 ~ "Driver cash"

---
## Highlights

- **Driver cash.** Payments > Driver cash shows each driver's cash float: what they collected on cash-on-delivery orders, what they handed in, and what they still hold. Each hand-in is a journal entry.
- **Cash desk.** Payments > Cash desk is where staff confirm a driver's hand-in. A confirmed hand-in becomes revenue, or pays the order's invoice when there is one. Shorts and overs post to Cash over and short as a loss or gain, and a hand-in can be reversed.
- **Revenue for the amount asked.** COD revenue is recognised for the amount the orders asked for, not the amount handed in, so a short never hides as lower revenue.
- **Cash limit per driver.** An organization can set how much cash a driver may hold. Past it, dispatch is told and the driver gets no more cash-on-delivery offers.
- **Journal numbers per company.** Journal entry numbers are unique per company rather than across the install. The migration replaces the global index, and a clash is retried.

---
## Upgrading

- **Requires** fleetbase/core-api ^2.0 and fleetbase/fleetops-api ^0.7.0, as v0.1.0 did. Driver cash is posted from FleetOps cash events, which arrive with fleetbase/fleetops v0.7.4; install that release to use it.
- Run `php artisan migrate` after upgrading (journal number index).
