# Architecture

## Goals
A pharmacy system for stock, purchasing, sales, returns and expiry control, where the numbers can be trusted.
The first version was a single offline HTML file (kept in `legacy/`). This is the server version: one shared
database, user accounts, and an API any screen (web, mobile, POS) can use.

## Stack and why
| Part | Choice | Why |
|---|---|---|
| Language | Python 3.12 | Readable, strong money/decimal support, easy for one person to maintain |
| API | FastAPI | Typed requests, automatic OpenAPI docs at `/docs` |
| ORM / migrations | SQLAlchemy 2 + Alembic | Mature, schema changes are versioned |
| Database | PostgreSQL 16 (SQLite for tests and quick local runs) | Transactions and row locks protect stock from double selling |
| Auth | JWT bearer tokens, scrypt password hashes | No extra services, no plaintext passwords |
| Packaging | Docker Compose | One command starts API + database |

## Layers (dependencies point inward)
```
frontend/       Arabic web screens (vanilla JS) calling the API
api/            HTTP only: routers, request/response schemas, auth dependencies
application/    Use cases: create_sale, create_purchase, customer_return, alerts ...
domain/         Pure rules: FEFO batch allocation, expiry maths, money rounding, errors
infrastructure/ SQLAlchemy models, DB session, password/JWT helpers
```
- `domain` imports nothing from the other layers, so the rules are tested without a database.
- `application` functions take a database session and a user; they hold the business flow.
- `api` turns `DomainError` subclasses into HTTP codes (404, 409, 422 ...). Routers contain no business logic.
- One request = one transaction (`api/deps.get_db`): all or nothing.

## Core rules
1. **Stock is by batch.** Each purchase line creates a `Batch` (batch no., expiry, cost, quantity on hand).
2. **FEFO selling.** Sales take from the batch that expires first. Expired batches are never sold.
3. **Append-only ledger.** Every change to stock writes a `StockMovement` (purchase, sale, customer_return,
   supplier_return, adjustment) with a signed quantity. For each batch, sum of movements = `qty_on_hand`.
4. **No overselling.** The sale checks total requested per drug first, locks the batch rows
   (`SELECT ... FOR UPDATE` on PostgreSQL), and a database check forbids negative stock.
5. **Money is `Decimal`/`NUMERIC(12,2)`**, never floats. A sale discount is applied per unit price, and totals are the sum of the stored line amounts.
6. **Returns are bounded.** A customer return must point at a sale line and cannot exceed what was sold and not yet returned.
7. **Stocktake corrections** are adjustments with a mandatory reason.

## Roles
| Role | Can |
|---|---|
| cashier | search drugs, sell, customer returns, view stock and alerts |
| pharmacist | + purchases, supplier returns, adjustments, edit drugs, daily report |
| admin | + manage users |

## Known limits / next steps
- Business timezone for the daily report is fixed to Africa/Cairo (`reports_service.BUSINESS_TZ`).
- Cancelling a whole sale is done by returning its lines; there is no "void" screen yet.
- The web screens are plain HTML/JS in `frontend/` (no build step), served by the API at `/`. `index.html` at the repo root is the old standalone version.
- Not included: barcode scanner UI, printing receipts, insurance/customer accounts, multi-branch.

## CI
A ready GitHub Actions workflow is at `docs/ci/github-actions-ci.yml`. Copy it to `.github/workflows/ci.yml`
(needs a token with the `workflow` scope, or add it through the GitHub web page).
