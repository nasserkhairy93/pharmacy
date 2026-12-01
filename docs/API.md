# API

Base path `/api/v1`. Interactive docs: `http://localhost:8000/docs`. Auth: `POST /auth/login` (form: username, password) returns a bearer token.

| Method & path | Role | Purpose |
|---|---|---|
| POST /auth/login, GET /auth/me | any | sign in, current user |
| POST/GET /users | admin | manage users |
| GET /drugs?q= | cashier+ | search by Arabic/English name, ingredient, barcode |
| POST /drugs, PATCH /drugs/{id} | pharmacist+ | add or edit a drug (price, min stock) |
| POST /purchases, GET /purchases | pharmacist+ | supplier invoice, creates batches |
| POST /sales, GET /sales, GET /sales/{id} | cashier+ | sale with FEFO allocation and discount |
| POST /returns/customer | cashier+ | return a sale line (`sale_movement_id` from the sale's `lines`) |
| POST /returns/supplier | pharmacist+ | return a batch to supplier |
| GET /stock, GET /stock/drugs/{id}/batches, /movements | cashier+ | inventory and item history |
| POST /stock/adjustments | pharmacist+ | stocktake correction |
| GET /alerts?days=90 | cashier+ | expired, near expiry, low stock |
| GET /reports/daily?day=YYYY-MM-DD | pharmacist+ | revenue, cost, profit, invoice count |

Errors: `{"error": "<code>", "detail": "..."}` with 401, 403, 404, 409 (insufficient_stock, conflict), 422.
