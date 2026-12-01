# Pharmacy System (نظام الصيدلية)

Backend and database for a pharmacy: drug catalog, supplier purchases by batch and expiry, sales (first-expired-first-out),
returns, stock, alerts, daily report. Roles: admin, pharmacist, cashier.

## Run (Docker)
```bash
cp .env.example .env      # edit the three values
docker compose up --build
docker compose exec api python -m scripts.import_catalog   # load ~25,000 drugs (catalog is at /data)
```
API docs: http://localhost:8000/docs . Sign in as `admin` with `ADMIN_PASSWORD`.
Note: the catalog file is copied to `/data` in the image; pass the path if needed: `python -m scripts.import_catalog /data/drug_catalog.csv.gz`.

## Run locally (no Docker, SQLite)
```bash
cd backend && pip install -r requirements-dev.txt
export PHARMACY_BOOTSTRAP_ADMIN_PASSWORD=choose-one
alembic upgrade head && python -m scripts.import_catalog
uvicorn app.main:app --reload
pytest -q
```

## Docs
[Architecture](docs/ARCHITECTURE.md) · [Database](docs/DATABASE.md) · [API](docs/API.md)

`index.html` is the first standalone version (data stays in the browser). It is not connected to this backend.
