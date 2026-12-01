from decimal import Decimal

from sqlalchemy import func, select
from sqlalchemy.orm import Session

from ..domain.errors import InsufficientStock, NotFound, ValidationFailed
from ..infrastructure.models import Batch, StockMovement, User
from .common import next_ref


def returnable_qty(db: Session, sale_move: StockMovement) -> int:
    done = db.execute(select(func.coalesce(func.sum(StockMovement.qty), 0)).where(
        StockMovement.returns_movement_id == sale_move.id)).scalar_one()
    return -sale_move.qty - int(done)


def customer_return(db: Session, user: User, movement_id: int, qty: int) -> StockMovement:
    orig = db.get(StockMovement, movement_id)
    if not orig or orig.type != "sale":
        raise NotFound("Sale line not found")
    if qty <= 0 or qty > returnable_qty(db, orig):
        raise ValidationFailed("Return quantity is more than what was sold and not yet returned")
    batch = db.get(Batch, orig.batch_id)
    batch.qty_on_hand += qty
    mv = StockMovement(type="customer_return", drug_id=orig.drug_id, batch_id=batch.id, qty=qty,
                       unit_price=orig.unit_price, unit_cost=orig.unit_cost,
                       ref=f"{next_ref(db, 'R')} / {orig.ref}", party=orig.party, sale_id=orig.sale_id,
                       returns_movement_id=orig.id, user_id=user.id)
    db.add(mv)
    db.flush()
    return mv


def supplier_return(db: Session, user: User, batch_id: int, qty: int, supplier: str, note: str = "") -> StockMovement:
    batch = db.execute(select(Batch).where(Batch.id == batch_id).with_for_update()).scalar_one_or_none()
    if not batch:
        raise NotFound("Batch not found")
    if qty <= 0:
        raise ValidationFailed("Quantity must be positive")
    if qty > batch.qty_on_hand:
        raise InsufficientStock(f"Batch has only {batch.qty_on_hand} units")
    batch.qty_on_hand -= qty
    mv = StockMovement(type="supplier_return", drug_id=batch.drug_id, batch_id=batch.id, qty=-qty,
                       unit_cost=batch.cost_price, ref=next_ref(db, "R"), party=supplier, note=note,
                       user_id=user.id)
    db.add(mv)
    db.flush()
    return mv
