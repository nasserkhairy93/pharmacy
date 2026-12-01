"""Pure stock rules. No database or web code here, so they are easy to test."""
from __future__ import annotations

import calendar
from dataclasses import dataclass
from datetime import date
from decimal import ROUND_HALF_UP, Decimal

from .errors import InsufficientStock, ValidationFailed

CENT = Decimal("0.01")


def money(value) -> Decimal:
    return Decimal(str(value)).quantize(CENT, rounding=ROUND_HALF_UP)


def month_end(year: int, month: int) -> date:
    """Drug expiry is printed as month/year and is valid through the last day of that month."""
    return date(year, month, calendar.monthrange(year, month)[1])


def parse_expiry(text: str) -> date:
    """Accepts 'YYYY-MM' or 'YYYY-MM-DD' (the day is replaced by the month end)."""
    try:
        parts = text.strip().split("-")
        return month_end(int(parts[0]), int(parts[1]))
    except (ValueError, IndexError) as exc:
        raise ValidationFailed("Expiry must look like YYYY-MM") from exc


def is_expired(expiry: date, today: date) -> bool:
    return expiry < today


def days_left(expiry: date, today: date) -> int:
    return (expiry - today).days


@dataclass(frozen=True)
class BatchView:
    id: int
    expiry: date
    qty: int


@dataclass(frozen=True)
class Allocation:
    batch_id: int
    qty: int


def allocate_fefo(batches: list[BatchView], qty: int, today: date) -> list[Allocation]:
    """First-expired-first-out. Expired batches are never sold.

    Raises InsufficientStock when the sellable quantity is not enough.
    """
    if qty <= 0:
        raise ValidationFailed("Quantity must be positive")
    sellable = sorted(
        (b for b in batches if b.qty > 0 and not is_expired(b.expiry, today)),
        key=lambda b: (b.expiry, b.id),
    )
    available = sum(b.qty for b in sellable)
    if available < qty:
        raise InsufficientStock(f"Only {available} sellable units available, {qty} requested")
    out: list[Allocation] = []
    need = qty
    for b in sellable:
        if need == 0:
            break
        take = min(need, b.qty)
        out.append(Allocation(b.id, take))
        need -= take
    return out


def apply_discount(gross: Decimal, discount_pct: Decimal) -> Decimal:
    if discount_pct < 0 or discount_pct > 100:
        raise ValidationFailed("Discount must be between 0 and 100")
    return money(gross * (Decimal(100) - discount_pct) / Decimal(100))
