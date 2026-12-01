# Pharmacy System (نظام الصيدلية)

Backend and database for a pharmacy: drug catalog, supplier purchases by batch and expiry, sales (first-expired-first-out),
returns, stock, alerts, daily report. Roles: admin, pharmacist, cashier.

## Run on your computer (one command)
Needs Python 3.10 or newer (https://www.python.org/downloads/).
```bash
git clone https://github.com/nasserkhairy93/pharmacy.git
cd pharmacy
python start.py        # Windows: py start.py
```
The first run takes about a minute: it creates `.venv`, installs packages, creates a local SQLite database (`pharmacy.db`),
loads about 25,000 drugs, and creates the admin user. The login (`admin` + a random password) is printed once and saved in `.local.env`.
Then open http://localhost:8000. The next runs start in a few seconds. API docs: http://localhost:8000/docs

Screens (Arabic, right to left): home, sell (with discount and print), buy from supplier, returns, stock with batches and history,
alerts (expired / near expiry / low), drugs, users. Cashier sees sell/returns/stock/alerts; pharmacist adds purchases, drugs, adjustments;
admin adds users.

Your data lives in `pharmacy.db`. Back it up by copying that file while the app is stopped.

## Run with Docker (PostgreSQL)
```bash
cp .env.example .env      # edit the three values
docker compose up --build
docker compose exec api python -m scripts.import_catalog /data/drug_catalog.csv.gz
```
Then open http://localhost:8000 and sign in as `admin` with `ADMIN_PASSWORD`. (Docker setup is untested so far.)

## Tests
```bash
cd backend && pip install -r requirements-dev.txt && pytest -q
```

## Docs
[Architecture](docs/ARCHITECTURE.md) · [Database](docs/DATABASE.md) · [API](docs/API.md)

`index.html` (repo root) is the first standalone version (data stays in the browser). It is separate from the new app.
