"""Load opening stock from an Excel sheet. Preview first, then --commit.

    python -m scripts.import_stock stock.xlsx                 (preview, writes stock_import_report.xlsx)
    python -m scripts.import_stock stock.xlsx --commit        (imports the confidently matched rows)
    python -m scripts.import_stock stock.xlsx --commit --fixed stock_import_report.xlsx
        (also imports rows from the report's "review" sheet where you filled the drug_id column)

Sheet columns (row 1 = header): B item name, C whole boxes, D loose strips, E total strips,
F box price, G price per strip, I expiry date, J note ("Exp" etc.). Quantities are stored in STRIPS.
Cost per strip = G (or box price / strips per box when G is empty or a formula). The drugs' selling
prices are not changed. The "Exp" note means "expires in 2027, track it": those rows are imported with their dates.
Each imported drug gets strips_per_box (so the sell screen can sell a box or single strips). Re-running is refused once an opening-stock purchase exists.
"""
import argparse
import re
import sys
from collections import defaultdict
from datetime import date, datetime
from decimal import Decimal
from pathlib import Path

import openpyxl
from sqlalchemy import select

from app.domain.stock import money, month_end
from app.infrastructure.db import SessionLocal
from app.infrastructure.models import Batch, Drug, Purchase, StockMovement, User
from app.application import purchasing_service
from app.application.common import next_ref

INVOICE = "OPENING-STOCK"
REPORT = "stock_import_report.xlsx"


def tokens(text: str) -> list[str]:
    text = (text or "").upper().replace("MCG", " MCG ").replace("MG", " MG ")
    return re.findall(r"[A-Z]+|\d+(?:\.\d+)?", text.replace("-", " "))


def num(v):
    return float(v) if isinstance(v, (int, float)) and not isinstance(v, bool) else None


def read_sheet(path: str) -> list[dict]:
    ws = openpyxl.load_workbook(path, data_only=False)[openpyxl.load_workbook(path).sheetnames[0]]
    rows = []
    for n, r in enumerate(ws.iter_rows(min_row=2, values_only=True), 2):
        r = list(r) + [None] * 12
        name = (str(r[1]).strip() if r[1] else "")
        if not name:
            continue
        boxes, loose, total, boxp, stripp = (num(r[2]), num(r[3]), num(r[4]), num(r[5]), num(r[6]))
        exp = r[8]
        notes, problems = [], []
        if isinstance(exp, datetime):
            exp = exp.date()
        elif not isinstance(exp, date):
            exp = None
            problems.append("no valid expiry date")
        if r[9]:
            notes.append(str(r[9]).strip())
        spb = (total - (loose or 0)) / boxes if boxes and total is not None else None
        if spb is None and boxp and stripp:  # no whole boxes counted: work it out from the two prices
            spb = round(boxp / stripp)
        if spb is not None and abs(spb - round(spb)) > 1e-9:
            problems.append("strips do not divide into whole boxes")
        if total is None or total <= 0:
            problems.append("no total strips")
        cost = stripp
        if cost is None and boxp and spb:
            cost = round(boxp / spb, 2)
        if cost is None:
            problems.append("no strip price")
        elif spb and boxp and abs(boxp / spb - cost) > 0.5:
            problems.append(f"strip price {cost:g} does not match box price {boxp:g} / {spb:g} strips = {boxp / spb:.2f}")
        rows.append(dict(row=n, name=name, boxes=boxes, loose=loose, total=total, box_price=boxp, cost=cost,
                         spb=spb, expiry=exp, note=" ".join(notes), problems=problems))
    return rows


def build_index(db):
    idx = []
    for d in db.execute(select(Drug).where(Drug.active.is_(True))).scalars():
        idx.append((d, set(tokens(d.name_en))))
    return idx


def match(row, idx):
    want = tokens(row["name"])
    if not want:
        return None, []
    ws = set(want)
    cands = [d for d, t in idx if ws <= t]
    if row["box_price"] is not None:
        by_price = [d for d in cands if abs(float(d.price) - row["box_price"]) < 0.01]
        if len(by_price) == 1:
            return by_price[0], cands
        if by_price:
            cands = by_price
    if len(cands) == 1:
        return cands[0], cands
    if cands:
        # prefer the candidate whose name has the fewest extra words
        return None, sorted(cands, key=lambda d: len(tokens(d.name_en)))[:5]
    # no full match: suggest by overlap, never auto-import
    scored = sorted(idx, key=lambda x: -len(ws & x[1]) / (len(ws | x[1]) or 1))[:3]
    return None, [d for d, t in scored if ws & t]


def run(path, commit, fixed):
    rows = read_sheet(path)
    with SessionLocal() as db:
        idx = build_index(db)
        good, review, unmatched = [], [], []
        for r in rows:
            d, cands = match(r, idx)
            r["drug"], r["cands"] = d, cands
            if d and r["total"] and r["total"] > 0 and r["cost"] is not None and r["expiry"]:
                good.append(r)
            elif d:
                review.append(r)
            elif r["cands"]:
                review.append(r)
            else:
                unmatched.append(r)
        extra = {}
        if fixed:
            ws = openpyxl.load_workbook(fixed)["review"]
            for rr in ws.iter_rows(min_row=2, values_only=True):
                if rr[0] and rr[1]:
                    extra[int(rr[0])] = int(rr[1])
        used = []
        for r in review + unmatched:
            if r["row"] in extra:
                d = db.get(Drug, extra[r["row"]])
                if d and r["total"] and r["cost"] is not None and r["expiry"]:
                    r["drug"] = d
                    used.append(r)
        print(f"Sheet rows: {len(rows)}   matched: {len(good)}   need review: {len(review)}   "
              f"not found: {len(unmatched)}   fixed by you: {len(used)}")
        write_report(good, review, unmatched, rows)
        if not commit:
            print(f"\nPreview only, nothing imported. Open {REPORT} and check it.")
            print("To import: run the same command again with --commit")
            return
        if db.execute(select(Purchase).where(Purchase.supplier_invoice_no == INVOICE)).first():
            sys.exit("Opening stock was already imported (OPENING-STOCK exists). Nothing changed.")
        admin = db.execute(select(User).where(User.role == "admin").order_by(User.id)).scalars().first()
        sup = purchasing_service.get_or_create_supplier(db, "Opening stock")
        today = date.today()
        p = Purchase(ref=next_ref(db, "P"), supplier_id=sup.id, supplier_invoice_no=INVOICE, invoice_date=today,
                     total=Decimal("0"), created_by=admin.id)
        db.add(p)
        db.flush()
        total = Decimal("0")
        for r in good + used:
            cost = money(r["cost"])
            qty = int(round(r["total"]))
            exp = month_end(r["expiry"].year, r["expiry"].month)
            b = Batch(drug_id=r["drug"].id, batch_no="OPENING", expiry=exp,
                      qty_on_hand=qty, cost_price=cost)
            db.add(b)
            if r["spb"] and r["spb"] >= 1 and not r["drug"].strips_per_box:
                r["drug"].strips_per_box = int(round(r["spb"]))
            db.flush()
            note = ("opening stock, qty in strips" + (f", sheet note: {r['note']}" if r["note"] else ""))[:255]
            db.add(StockMovement(type="purchase", drug_id=r["drug"].id, batch_id=b.id, qty=qty, unit_cost=cost,
                                 ref=INVOICE, party=sup.name, note=note, purchase_id=p.id, user_id=admin.id))
            total += cost * qty
        p.total = money(total)
        db.commit()
        print(f"Imported {len(good) + len(used)} items, total cost {p.total}. Skipped {len(rows) - len(good) - len(used)}.")


def write_report(good, review, unmatched, rows):
    wb = openpyxl.Workbook()
    ws = wb.active
    ws.title = "review"
    ws.append(["sheet_row", "drug_id (fill to import)", "item in your sheet", "box price", "total strips", "expiry",
               "note", "problems", "option 1", "option 2", "option 3", "option 4", "option 5"])
    for r in review + unmatched:
        opts = [f"{d.id} | {d.name_en} | {d.price}" for d in r["cands"]]
        ws.append([r["row"], r["drug"].id if r["drug"] else None, r["name"], r["box_price"], r["total"],
                   r["expiry"], r["note"], "; ".join(r["problems"]) + ("" if r["cands"] else "not found in catalog")] + opts)
    ws2 = wb.create_sheet("matched")
    ws2.append(["sheet_row", "item in your sheet", "catalog name", "catalog price", "total strips", "cost per strip",
                "expiry", "note", "problems"])
    for r in good:
        ws2.append([r["row"], r["name"], r["drug"].name_en, float(r["drug"].price), r["total"], r["cost"],
                    r["expiry"], r["note"], "; ".join(r["problems"])])
    wb.save(REPORT)


if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    ap.add_argument("xlsx")
    ap.add_argument("--commit", action="store_true")
    ap.add_argument("--fixed")
    a = ap.parse_args()
    run(a.xlsx, a.commit, a.fixed)
