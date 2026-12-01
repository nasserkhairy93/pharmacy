from datetime import date
from decimal import Decimal

from sqlalchemy import select
from sqlalchemy.orm import Session

from ..domain.errors import ValidationFailed
from ..domain.stock import money, parse_expiry
from ..infrastructure.models import Batch, Purchase, StockMovement, Supplier, User
from . import catalog_service
from .common import next_ref


def get_or_create_supplier(db: Session, name: str) -> Supplier:
    name = name.strip()
    if not name:
        raise ValidationFailed("Supplier name is required")
    sup = db.execute(select(Supplier).where(Supplier.name == name)).scalar_one_or_none()
    if not sup:
        sup = Supplier(name=name)
        db.add(sup)
        db.flush()
    return sup


def create_purchase(db: Session, user: User, supplier_name: str, invoice_no: str,
                    invoice_date: date, lines: list[dict]) -> Purchase:
    if not lines:
        raise ValidationFailed("Invoice needs at least one line")
    supplier = get_or_create_supplier(db, supplier_name)
    ref = next_ref(db, "P")
    purchase = Purchase(ref=ref, supplier_id=supplier.id, supplier_invoice_no=invoice_no,
                        invoice_date=invoice_date, total=Decimal("0"), created_by=user.id)
    db.add(purchase)
    db.flush()
    total = Decimal("0")
    for ln in lines:
        drug = catalog_service.get(db, ln["drug_id"])
        if ln["qty"] <= 0 or Decimal(ln["cost"]) <= 0:
            raise ValidationFailed("Quantity and cost must be positive")
        cost = money(ln["cost"])
        batch = Batch(drug_id=drug.id, batch_no=ln.get("batch_no") or "-",
                      expiry=parse_expiry(ln["expiry"]), qty_on_hand=ln["qty"], cost_price=cost)
        db.add(batch)
        db.flush()
        if ln.get("sell_price") is not None:
            drug.price = money(ln["sell_price"])
        db.add(StockMovement(type="purchase", drug_id=drug.id, batch_id=batch.id, qty=ln["qty"],
                             unit_cost=cost, ref=purchase.supplier_invoice_no or ref, party=supplier.name,
                             purchase_id=purchase.id, user_id=user.id))
        total += cost * ln["qty"]
    purchase.total = money(total)
    db.flush()
    return purchase
