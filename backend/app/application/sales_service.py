from datetime import date
from decimal import Decimal

from sqlalchemy import select
from sqlalchemy.orm import Session

from ..domain.errors import NotFound, ValidationFailed
from ..domain.stock import BatchView, allocate_fefo, apply_discount, money
from ..infrastructure.models import Batch, Sale, StockMovement, User
from . import catalog_service
from .common import next_ref


def create_sale(db: Session, user: User, lines: list[dict], discount_pct: Decimal,
                customer: str, today: date) -> Sale:
    if not lines:
        raise ValidationFailed("Invoice needs at least one line")
    apply_discount(Decimal(0), discount_pct)  # validates the range
    keep = (Decimal(100) - discount_pct) / Decimal(100)
    sale = Sale(ref=next_ref(db, "S"), customer=customer, discount_pct=discount_pct,
                gross_total=Decimal("0"), net_total=Decimal("0"), created_by=user.id)
    db.add(sale)
    db.flush()
    gross = net = Decimal("0")
    # Total requested per drug, so two lines for the same drug cannot oversell together.
    wanted: dict[int, int] = {}
    for ln in lines:
        wanted[ln["drug_id"]] = wanted.get(ln["drug_id"], 0) + ln["qty"]
    plan = {}
    for drug_id, qty in wanted.items():
        batches = db.execute(select(Batch).where(Batch.drug_id == drug_id, Batch.qty_on_hand > 0)
                             .order_by(Batch.expiry, Batch.id).with_for_update()).scalars().all()
        views = [BatchView(b.id, b.expiry, b.qty_on_hand) for b in batches]
        allocate_fefo(views, qty, today)  # raises InsufficientStock for the whole drug first
        plan[drug_id] = {b.id: b for b in batches}
    for ln in lines:
        drug = catalog_service.get(db, ln["drug_id"])
        price = money(ln["unit_price"]) if ln.get("unit_price") is not None else drug.price
        net_unit = money(price * keep)
        pool = plan[drug.id]
        views = [BatchView(b.id, b.expiry, b.qty_on_hand) for b in pool.values()]
        for alloc in allocate_fefo(views, ln["qty"], today):
            batch = pool[alloc.batch_id]
            batch.qty_on_hand -= alloc.qty
            db.add(StockMovement(type="sale", drug_id=drug.id, batch_id=batch.id, qty=-alloc.qty,
                                 unit_price=net_unit, unit_cost=batch.cost_price, ref=sale.ref,
                                 party=customer, sale_id=sale.id, user_id=user.id))
        gross += price * ln["qty"]
        net += net_unit * ln["qty"]
    sale.gross_total, sale.net_total = money(gross), money(net)
    db.flush()
    return sale


def get_sale(db: Session, sale_id: int) -> tuple[Sale, list[StockMovement]]:
    sale = db.get(Sale, sale_id)
    if not sale:
        raise NotFound(f"Sale {sale_id} not found")
    moves = db.execute(select(StockMovement).where(StockMovement.sale_id == sale_id)
                       .order_by(StockMovement.id)).scalars().all()
    return sale, list(moves)
