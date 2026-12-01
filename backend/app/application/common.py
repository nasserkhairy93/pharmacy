from sqlalchemy import select
from sqlalchemy.orm import Session

from ..infrastructure.models import Counter


def next_ref(db: Session, prefix: str) -> str:
    """Next document number. The row lock keeps numbers unique under concurrent writers."""
    row = db.execute(select(Counter).where(Counter.name == prefix).with_for_update()).scalar_one_or_none()
    if row is None:
        row = Counter(name=prefix, value=0)
        db.add(row)
    row.value += 1
    db.flush()
    return f"{prefix}-{row.value:04d}"
