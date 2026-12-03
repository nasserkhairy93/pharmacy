from __future__ import annotations

from datetime import date, datetime, timezone
from decimal import Decimal

from sqlalchemy import (
    CheckConstraint, Date, DateTime, ForeignKey, Index, Integer, Numeric, String, Text, UniqueConstraint,
)
from sqlalchemy.orm import Mapped, mapped_column, relationship

from .db import Base


def utcnow() -> datetime:
    return datetime.now(timezone.utc)


MONEY = Numeric(12, 2)


class User(Base):
    __tablename__ = "users"
    id: Mapped[int] = mapped_column(primary_key=True)
    username: Mapped[str] = mapped_column(String(64), unique=True)
    full_name: Mapped[str] = mapped_column(String(128), default="")
    password_hash: Mapped[str] = mapped_column(String(256))
    role: Mapped[str] = mapped_column(String(16))
    active: Mapped[bool] = mapped_column(default=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow)


class Drug(Base):
    __tablename__ = "drugs"
    id: Mapped[int] = mapped_column(primary_key=True)
    name_en: Mapped[str] = mapped_column(String(255))
    name_ar: Mapped[str] = mapped_column(String(255), default="")
    active_ingredient: Mapped[str] = mapped_column(Text, default="")
    manufacturer: Mapped[str] = mapped_column(String(255), default="")
    barcode: Mapped[str | None] = mapped_column(String(64), unique=True, nullable=True)
    price: Mapped[Decimal] = mapped_column(MONEY, default=Decimal("0"))  # selling price per pack
    min_stock: Mapped[int] = mapped_column(Integer, default=5)
    strips_per_box: Mapped[int | None] = mapped_column(Integer, nullable=True)  # stock is counted in strips when set
    active: Mapped[bool] = mapped_column(default=True)
    __table_args__ = (
        CheckConstraint("price >= 0", name="ck_drug_price"),
        UniqueConstraint("name_en", "manufacturer", name="uq_drug_name_mfr"),
        Index("ix_drugs_name_en", "name_en"),
        Index("ix_drugs_name_ar", "name_ar"),
    )


class Supplier(Base):
    __tablename__ = "suppliers"
    id: Mapped[int] = mapped_column(primary_key=True)
    name: Mapped[str] = mapped_column(String(160), unique=True)
    phone: Mapped[str] = mapped_column(String(32), default="")


class Batch(Base):
    """A received lot of one drug. qty_on_hand is the live balance."""
    __tablename__ = "batches"
    id: Mapped[int] = mapped_column(primary_key=True)
    drug_id: Mapped[int] = mapped_column(ForeignKey("drugs.id"))
    batch_no: Mapped[str] = mapped_column(String(64), default="-")
    expiry: Mapped[date] = mapped_column(Date)
    qty_on_hand: Mapped[int] = mapped_column(Integer, default=0)
    cost_price: Mapped[Decimal] = mapped_column(MONEY)
    drug: Mapped[Drug] = relationship()
    __table_args__ = (
        CheckConstraint("qty_on_hand >= 0", name="ck_batch_qty"),
        Index("ix_batches_drug_expiry", "drug_id", "expiry"),
    )


class Purchase(Base):
    __tablename__ = "purchases"
    id: Mapped[int] = mapped_column(primary_key=True)
    ref: Mapped[str] = mapped_column(String(32), unique=True)
    supplier_id: Mapped[int] = mapped_column(ForeignKey("suppliers.id"))
    supplier_invoice_no: Mapped[str] = mapped_column(String(64), default="")
    invoice_date: Mapped[date] = mapped_column(Date)
    total: Mapped[Decimal] = mapped_column(MONEY)
    created_by: Mapped[int] = mapped_column(ForeignKey("users.id"))
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow)
    supplier: Mapped[Supplier] = relationship()


class Sale(Base):
    __tablename__ = "sales"
    id: Mapped[int] = mapped_column(primary_key=True)
    ref: Mapped[str] = mapped_column(String(32), unique=True)
    customer: Mapped[str] = mapped_column(String(128), default="")
    discount_pct: Mapped[Decimal] = mapped_column(Numeric(5, 2), default=Decimal("0"))
    gross_total: Mapped[Decimal] = mapped_column(MONEY)
    net_total: Mapped[Decimal] = mapped_column(MONEY)
    created_by: Mapped[int] = mapped_column(ForeignKey("users.id"))
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow)


class StockMovement(Base):
    """Append-only ledger. qty is signed: + into stock, - out of stock."""
    __tablename__ = "stock_movements"
    id: Mapped[int] = mapped_column(primary_key=True)
    created_at: Mapped[datetime] = mapped_column(DateTime(timezone=True), default=utcnow, index=True)
    type: Mapped[str] = mapped_column(String(24), index=True)
    drug_id: Mapped[int] = mapped_column(ForeignKey("drugs.id"), index=True)
    batch_id: Mapped[int] = mapped_column(ForeignKey("batches.id"))
    qty: Mapped[int] = mapped_column(Integer)
    unit_price: Mapped[Decimal] = mapped_column(MONEY, default=Decimal("0"))  # net sale price per unit
    unit_cost: Mapped[Decimal] = mapped_column(MONEY, default=Decimal("0"))
    ref: Mapped[str] = mapped_column(String(48), default="")
    party: Mapped[str] = mapped_column(String(160), default="")
    note: Mapped[str] = mapped_column(String(255), default="")
    purchase_id: Mapped[int | None] = mapped_column(ForeignKey("purchases.id"), nullable=True)
    sale_id: Mapped[int | None] = mapped_column(ForeignKey("sales.id"), nullable=True, index=True)
    returns_movement_id: Mapped[int | None] = mapped_column(ForeignKey("stock_movements.id"), nullable=True)
    user_id: Mapped[int] = mapped_column(ForeignKey("users.id"))
    drug: Mapped[Drug] = relationship()
    batch: Mapped[Batch] = relationship()
    __table_args__ = (CheckConstraint("qty <> 0", name="ck_move_qty"),)


class Counter(Base):
    """Document number sequences (S-0001, P-0001, R-0001)."""
    __tablename__ = "counters"
    name: Mapped[str] = mapped_column(String(16), primary_key=True)
    value: Mapped[int] = mapped_column(Integer, default=0)
