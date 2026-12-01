from datetime import date

import pytest

from app.domain.errors import InsufficientStock, ValidationFailed
from app.domain.stock import BatchView, allocate_fefo, parse_expiry


def test_expiry_is_month_end():
    assert parse_expiry("2027-02") == date(2027, 2, 28)
    assert parse_expiry("2028-02") == date(2028, 2, 29)
    with pytest.raises(ValidationFailed):
        parse_expiry("02/2027")


def test_fefo_takes_earliest_first_and_skips_expired():
    today = date(2026, 12, 2)
    batches = [BatchView(1, date(2027, 6, 30), 10), BatchView(2, date(2026, 11, 30), 50),
               BatchView(3, date(2027, 1, 31), 4)]
    out = allocate_fefo(batches, 7, today)
    assert [(a.batch_id, a.qty) for a in out] == [(3, 4), (1, 3)]


def test_fefo_insufficient_ignores_expired_stock():
    with pytest.raises(InsufficientStock):
        allocate_fefo([BatchView(1, date(2026, 1, 31), 99)], 1, date(2026, 12, 2))
