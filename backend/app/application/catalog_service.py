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


def by_barcode(db: Session, code: str) -> Drug:
    drug = db.execute(select(Drug).where(Drug.barcode == code.strip(), Drug.active.is_(True))).scalars().first()
    if not drug:
        raise NotFound(f"No drug with barcode {code}")
    return drug


def _check_barcode(db: Session, data: dict, own_id: int | None = None) -> None:
    if "barcode" not in data:
        return
    code = (data["barcode"] or "").strip() or None
    data["barcode"] = code
    if code:
        other = db.execute(select(Drug).where(Drug.barcode == code)).scalars().first()
        if other and other.id != own_id:
            raise Conflict(f"This barcode is already linked to: {other.name_en}")


def create(db: Session, **data) -> Drug:
    data["name_en"] = data["name_en"].strip().upper()
    _check_barcode(db, data)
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
    _check_barcode(db, changes, drug_id)
    for key, value in changes.items():
        if value is not None or key == "barcode":
            setattr(drug, key, Decimal(value) if key == "price" else value)
    db.flush()
    return drug
