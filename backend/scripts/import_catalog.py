"""Load the drug catalog (data/drug_catalog.csv.gz) into the drugs table. Safe to re-run.

    python -m scripts.import_catalog [path]
"""
import csv
import gzip
import sys
from decimal import Decimal, InvalidOperation
from pathlib import Path

from sqlalchemy import select

from app.infrastructure.db import SessionLocal
from app.infrastructure.models import Drug

DEFAULT = Path(__file__).resolve().parents[2] / "data" / "drug_catalog.csv.gz"


def run(path: Path = DEFAULT) -> int:
    added = 0
    with SessionLocal() as db, gzip.open(path, "rt", encoding="utf-8", newline="") as f:
        seen = {(n, m) for n, m in db.execute(select(Drug.name_en, Drug.manufacturer))}
        for row in csv.DictReader(f):
            key = (row["name_en"].strip().upper(), row["manufacturer"].strip())
            if key in seen or not key[0]:
                continue
            try:
                price = Decimal(row["price"] or "0")
            except InvalidOperation:
                price = Decimal("0")
            db.add(Drug(name_en=key[0], name_ar=row["name_ar"], active_ingredient=row["active_ingredient"],
                        manufacturer=key[1], price=max(price, Decimal("0"))))
            seen.add(key)
            added += 1
            if added % 5000 == 0:
                db.flush()
        db.commit()
    return added


if __name__ == "__main__":
    print(f"Imported {run(Path(sys.argv[1]) if len(sys.argv) > 1 else DEFAULT)} drugs")
