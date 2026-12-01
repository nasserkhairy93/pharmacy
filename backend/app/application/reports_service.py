from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal
from zoneinfo import ZoneInfo

from sqlalchemy import func, select
from sqlalchemy.orm import Session

from ..domain.stock import money
from ..infrastructure.models import StockMovement

BUSINESS_TZ = ZoneInfo("Africa/Cairo")


def local_today() -> date:
    return datetime.now(BUSINESS_TZ).date()


def day_bounds_utc(day: date) -> tuple[datetime, datetime]:
    start = datetime.combine(day, time.min, tzinfo=BUSINESS_TZ).astimezone(timezone.utc)
    return start, start + timedelta(days=1)


def daily(db: Session, day: date) -> dict:
    start, end = day_bounds_utc(day)
    rows = db.execute(select(StockMovement).where(
        StockMovement.created_at >= start, StockMovement.created_at < end,
        StockMovement.type.in_(("sale", "customer_return")))).scalars().all()
    revenue = cost = Decimal("0")
    invoices = set()
    for m in rows:  # sale qty is negative, return qty is positive
        revenue += -m.qty * m.unit_price
        cost += -m.qty * m.unit_cost
        if m.type == "sale":
            invoices.add(m.sale_id)
    return {"date": day, "revenue": money(revenue), "cost": money(cost),
            "profit": money(revenue - cost), "invoices": len(invoices)}
