from datetime import date, timedelta

from sqlalchemy import func, select
from sqlalchemy.orm import Session

from ..domain.errors import NotFound, ValidationFailed
from ..infrastructure.models import Batch, Drug, StockMovement, User
from . import catalog_service


def stock_levels(db: Session, today: date, q: str = "", limit: int = 100, offset: int = 0) -> list[dict]:
    """One row per drug that has stock or history, with its next expiry and value at cost."""
    stmt = (select(Drug, func.coalesce(func.sum(Batch.qty_on_hand), 0),
                   func.min(Batch.expiry).filter(Batch.qty_on_hand > 0),
                   func.coalesce(func.sum(Batch.qty_on_hand * Batch.cost_price), 0))
            .join(Batch, Batch.drug_id == Drug.id).group_by(Drug.id))
    for term in q.strip().split():
        like = f"%{term}%"
        stmt = stmt.where(Drug.name_en.ilike(like) | Drug.name_ar.ilike(like) | Drug.active_ingredient.ilike(like))
    rows = db.execute(stmt.order_by(Drug.name_en).limit(limit).offset(offset)).all()
    return [{"drug": d, "qty": int(qty), "next_expiry": exp, "cost_value": val,
             "low": int(qty) <= d.min_stock, "expired_or_near": bool(exp and exp <= today + timedelta(days=90))}
            for d, qty, exp, val in rows]


def batches_for_drug(db: Session, drug_id: int) -> list[Batch]:
    catalog_service.get(db, drug_id)
    return list(db.execute(select(Batch).where(Batch.drug_id == drug_id).order_by(Batch.expiry)).scalars())


def movements_for_drug(db: Session, drug_id: int) -> list[StockMovement]:
    catalog_service.get(db, drug_id)
    return list(db.execute(select(StockMovement).where(StockMovement.drug_id == drug_id)
                           .order_by(StockMovement.id)).scalars())


def adjust(db: Session, user: User, batch_id: int, new_qty: int, reason: str) -> StockMovement | None:
    """Stocktake correction. Records the difference as an ADJUSTMENT movement."""
    if new_qty < 0 or not reason.strip():
        raise ValidationFailed("New quantity must be >= 0 and a reason is required")
    batch = db.execute(select(Batch).where(Batch.id == batch_id).with_for_update()).scalar_one_or_none()
    if not batch:
        raise NotFound("Batch not found")
    diff = new_qty - batch.qty_on_hand
    if diff == 0:
        return None
    batch.qty_on_hand = new_qty
    mv = StockMovement(type="adjustment", drug_id=batch.drug_id, batch_id=batch.id, qty=diff,
                       unit_cost=batch.cost_price, note=reason, user_id=user.id, ref="ADJ")
    db.add(mv)
    db.flush()
    return mv


def alerts(db: Session, today: date, days: int) -> dict:
    live = select(Batch).where(Batch.qty_on_hand > 0)
    expired = db.execute(live.where(Batch.expiry < today).order_by(Batch.expiry)).scalars().all()
    soon = db.execute(live.where(Batch.expiry >= today, Batch.expiry <= today + timedelta(days=days))
                      .order_by(Batch.expiry)).scalars().all()
    totals = (select(Drug, func.coalesce(func.sum(Batch.qty_on_hand), 0).label("q"))
              .join(Batch, Batch.drug_id == Drug.id, isouter=True).group_by(Drug.id)
              .having(func.coalesce(func.sum(Batch.qty_on_hand), 0) <= Drug.min_stock))
    history = select(StockMovement.drug_id).distinct()
    low = [(d, int(q)) for d, q in db.execute(totals.where(Drug.id.in_(history))).all()]
    return {"expired": list(expired), "near_expiry": list(soon), "low_stock": low}
