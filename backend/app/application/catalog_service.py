from decimal import Decimal

from sqlalchemy import or_, select
from sqlalchemy.orm import Session

from ..domain.errors import Conflict, NotFound
from ..infrastructure.models import Drug


def search(db: Session, q: str = "", limit: int = 30, offset: int = 0) -> list[Drug]:
    stmt = select(Drug).where(Drug.active.is_(True))
    for term in q.strip().split():
        like = f"%{term}%"
        stmt = stmt.where(or_(
            Drug.name_en.ilike(like), Drug.name_ar.ilike(like),
            Drug.active_ingredient.ilike(like), Drug.barcode == term,
        ))
    return list(db.execute(stmt.order_by(Drug.name_en).limit(limit).offset(offset)).scalars())


def get(db: Session, drug_id: int) -> Drug:
    drug = db.get(Drug, drug_id)
    if not drug:
        raise NotFound(f"Drug {drug_id} not found")
    return drug


def create(db: Session, **data) -> Drug:
    data["name_en"] = data["name_en"].strip().upper()
    exists = db.execute(select(Drug.id).where(
        Drug.name_en == data["name_en"], Drug.manufacturer == data.get("manufacturer", ""))).first()
    if exists:
        raise Conflict("A drug with this name and manufacturer already exists")
    drug = Drug(**data)
    db.add(drug)
    db.flush()
    return drug


def update(db: Session, drug_id: int, **changes) -> Drug:
    drug = get(db, drug_id)
    for key, value in changes.items():
        if value is not None:
            setattr(drug, key, Decimal(value) if key == "price" else value)
    db.flush()
    return drug
