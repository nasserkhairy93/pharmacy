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

## Load opening stock from Excel
Put the sheet in the pharmacy folder (for example `stock.xlsx`), stop the program, then:
```bash
python start.py --import-stock stock.xlsx             # preview only, writes stock_import_report.xlsx in backend/
python start.py --import-stock stock.xlsx --commit    # imports the matched rows as one purchase "OPENING-STOCK"
```
Quantities are stored in strips; each drug remembers its strips per box, and the sell screen can sell a box or single strips. Items not matched to the catalog are skipped and listed in the report
(sheet `review`; fill its `drug_id` column and run again with `--fixed backend/stock_import_report.xlsx` to add them).
It refuses to run twice. Column layout is in `backend/scripts/import_stock.py`.

## Use your phone as a barcode scanner
No barcode reader needed: the phone camera scans, and the sale goes into the program on your computer.
1. Computer and phone on the **same Wi-Fi**.
2. On the computer run `python start.py --phone` (Windows: `py start.py --phone`). It prints a link like `https://192.168.1.20:8443` and a QR code.
   If Windows asks about the firewall, choose **Allow** (private network).
3. On the phone, scan the QR code or type the link. The browser warns about the certificate (the program makes its own, on your computer): tap **Advanced / Show details**, then **Continue**. Do this once.
4. Log in on the phone, open **بيع** (Sell), tap **📷 مسح باركود**, allow the camera, point it at the box. Each scan adds the drug to the invoice (same box again = +1). Finish the sale on the phone or on the computer screen (open the same invoice screen, data is shared).
5. First time a box is scanned the program does not know it: choose the drug from the list once (pharmacist or admin), and the barcode is saved. After that it is recognised instantly.
You can also type a barcode number in the scanner box. The same 📷 button is in every drug search (buy, returns, stock, drugs).

Notes: the phone address changes if your router gives the computer a new IP; just run the command again and use the new link. The invoice cart is kept in each device's screen, so finish the sale on the device you scanned on.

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
