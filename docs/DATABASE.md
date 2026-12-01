# Database

Tables (see `backend/app/infrastructure/models.py`, migration `backend/alembic/versions/0001_initial_schema.py`):

- `users` (username, password_hash, role, active)
- `drugs` (name_en, name_ar, active_ingredient, manufacturer, barcode, price, min_stock) - seeded with ~25,000 Egyptian drugs
- `suppliers` (name)
- `purchases` (ref P-0001, supplier, invoice no/date, total)
- `batches` (drug, batch_no, expiry, qty_on_hand >= 0, cost_price)
- `sales` (ref S-0001, customer, discount_pct, gross_total, net_total)
- `stock_movements` (append-only ledger: type, drug, batch, signed qty, unit_price, unit_cost, links to purchase/sale/original sale line)
- `counters` (document number sequences)

Relations: purchase -> movements -> batch; sale -> movements -> batch; customer return -> movement of the original sale line.

Catalog source: `data/drug_catalog.csv.gz` (from karem505/egyptian-drug-database, CC0). Prices are approximate;
update them when the regulator changes prices. 4 rows were dropped on import because they had the same name and manufacturer as another row.
