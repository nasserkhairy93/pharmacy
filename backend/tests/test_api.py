from datetime import date


def months_ahead(n: int) -> str:
    d = date.today()
    total = d.year * 12 + d.month - 1 + n
    return f"{total // 12}-{total % 12 + 1:02d}"


def buy(client, headers, drug_id, qty, expiry, cost="12.00", batch="B1", sell=None):
    body = {"supplier": "Al Amal", "supplier_invoice_no": "INV-9", "lines": [
        {"drug_id": drug_id, "qty": qty, "batch_no": batch, "expiry": expiry, "cost": cost, "sell_price": sell}]}
    r = client.post("/api/v1/purchases", json=body, headers=headers)
    assert r.status_code == 201, r.text
    return r.json()


def sell(client, headers, drug_id, qty, **extra):
    return client.post("/api/v1/sales", json={"lines": [{"drug_id": drug_id, "qty": qty}], **extra},
                       headers=headers)


def test_requires_auth(client):
    assert client.get("/api/v1/drugs").status_code == 401
    assert client.get("/health").json() == {"status": "ok"}


def test_wrong_password(client):
    r = client.post("/api/v1/auth/login", data={"username": "admin", "password": "nope"})
    assert r.status_code == 401


def test_roles(client, admin, cashier, drug):
    assert client.get("/api/v1/drugs", headers=cashier).status_code == 200
    assert client.post("/api/v1/purchases", json={}, headers=cashier).status_code == 403
    assert client.get("/api/v1/users", headers=cashier).status_code == 403


def test_purchase_then_sale_fefo_and_totals(client, admin, drug):
    buy(client, admin, drug["id"], 10, months_ahead(12), batch="LATE")
    buy(client, admin, drug["id"], 5, months_ahead(3), batch="EARLY")
    r = sell(client, admin, drug["id"], 7, discount_pct="10", customer="Ali")
    assert r.status_code == 201, r.text
    s = r.json()
    assert s["ref"] == "S-0001"
    assert s["gross_total"] == "140.00" and s["net_total"] == "126.00"
    batches = {b["batch_no"]: b["qty_on_hand"] for b in
               client.get(f"/api/v1/stock/drugs/{drug['id']}/batches", headers=admin).json()}
    assert batches == {"EARLY": 0, "LATE": 8}
    assert len(s["lines"]) == 2  # sale spans two batches


def test_cannot_oversell_or_sell_expired(client, admin, drug):
    buy(client, admin, drug["id"], 3, "2020-01")
    r = sell(client, admin, drug["id"], 1)
    assert r.status_code == 409 and r.json()["error"] == "insufficient_stock"
    buy(client, admin, drug["id"], 2, months_ahead(6))
    assert sell(client, admin, drug["id"], 3).status_code == 409
    assert sell(client, admin, drug["id"], 2).status_code == 201


def test_duplicate_lines_cannot_oversell(client, admin, drug):
    buy(client, admin, drug["id"], 5, months_ahead(6))
    body = {"lines": [{"drug_id": drug["id"], "qty": 3}, {"drug_id": drug["id"], "qty": 3}]}
    assert client.post("/api/v1/sales", json=body, headers=admin).status_code == 409
    stock = client.get(f"/api/v1/stock/drugs/{drug['id']}/batches", headers=admin).json()
    assert stock[0]["qty_on_hand"] == 5  # failed sale changed nothing


def test_customer_return_limits(client, admin, drug):
    buy(client, admin, drug["id"], 10, months_ahead(6))
    sale = sell(client, admin, drug["id"], 4).json()
    line = sale["lines"][0]["id"]
    assert client.post("/api/v1/returns/customer", json={"sale_movement_id": line, "qty": 3}, headers=admin).status_code == 201
    assert client.post("/api/v1/returns/customer", json={"sale_movement_id": line, "qty": 2}, headers=admin).status_code == 422
    b = client.get(f"/api/v1/stock/drugs/{drug['id']}/batches", headers=admin).json()[0]
    assert b["qty_on_hand"] == 9


def test_supplier_return_and_adjustment(client, admin, drug):
    buy(client, admin, drug["id"], 10, months_ahead(6))
    batch = client.get(f"/api/v1/stock/drugs/{drug['id']}/batches", headers=admin).json()[0]
    r = client.post("/api/v1/returns/supplier", json={"batch_id": batch["id"], "qty": 4, "supplier": "Al Amal"}, headers=admin)
    assert r.status_code == 201 and r.json()["qty"] == -4
    assert client.post("/api/v1/returns/supplier", json={"batch_id": batch["id"], "qty": 7}, headers=admin).status_code == 409
    r = client.post("/api/v1/stock/adjustments", json={"batch_id": batch["id"], "new_qty": 5, "reason": "stocktake"}, headers=admin)
    assert r.json()["qty"] == -1
    moves = client.get(f"/api/v1/stock/drugs/{drug['id']}/movements", headers=admin).json()
    assert [m["type"] for m in moves] == ["purchase", "supplier_return", "adjustment"]
    assert sum(m["qty"] for m in moves) == 5  # ledger always equals the batch balance


def test_alerts(client, admin, drug):
    buy(client, admin, drug["id"], 2, "2020-01", batch="OLD")
    buy(client, admin, drug["id"], 3, months_ahead(1), batch="SOON")
    a = client.get("/api/v1/alerts?days=90", headers=admin).json()
    assert [b["batch_no"] for b in a["expired"]] == ["OLD"]
    assert [b["batch_no"] for b in a["near_expiry"]] == ["SOON"]
    assert a["low_stock"][0]["qty"] == 5


def test_daily_report_and_search(client, admin, drug):
    buy(client, admin, drug["id"], 10, months_ahead(6), cost="12.00")
    sell(client, admin, drug["id"], 2)
    rep = client.get("/api/v1/reports/daily", headers=admin).json()
    assert (rep["revenue"], rep["cost"], rep["profit"], rep["invoices"]) == ("40.00", "24.00", "16.00", 1)
    assert client.get("/api/v1/drugs?q=بانادول", headers=admin).json()[0]["id"] == drug["id"]
    assert client.get("/api/v1/drugs?q=panadol extra", headers=admin).json()[0]["id"] == drug["id"]
    assert client.get("/api/v1/drugs?q=zzzz", headers=admin).json() == []


def test_frontend_served(client):
    r = client.get("/")
    assert r.status_code == 200 and "نظام الصيدلية" in r.text
    assert client.get("/app.js").status_code == 200


def test_barcode_lookup_and_link(client, admin, cashier, drug):
    h = {"Authorization": admin["Authorization"]}
    assert client.get("/api/v1/drugs/by-barcode/6221234567890", headers=h).status_code == 404
    r = client.patch(f"/api/v1/drugs/{drug['id']}", json={"barcode": "6221234567890"}, headers=h)
    assert r.status_code == 200
    r = client.get("/api/v1/drugs/by-barcode/6221234567890", headers=cashier)
    assert r.status_code == 200 and r.json()["id"] == drug["id"]
    other = client.post("/api/v1/drugs", json={"name_en": "Other", "price": "5"}, headers=h).json()
    r = client.patch(f"/api/v1/drugs/{other['id']}", json={"barcode": "6221234567890"}, headers=h)
    assert r.status_code == 409
