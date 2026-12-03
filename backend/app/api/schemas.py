from datetime import date, datetime
from decimal import Decimal

from pydantic import BaseModel, ConfigDict, Field

from ..domain.enums import Role


class ORM(BaseModel):
    model_config = ConfigDict(from_attributes=True)


class Token(BaseModel):
    access_token: str
    token_type: str = "bearer"


class UserCreate(BaseModel):
    username: str = Field(min_length=3, max_length=64)
    password: str = Field(min_length=8, max_length=128)
    role: Role
    full_name: str = ""


class UserOut(ORM):
    id: int
    username: str
    full_name: str
    role: str
    active: bool


class DrugBase(BaseModel):
    name_ar: str = ""
    active_ingredient: str = ""
    manufacturer: str = ""
    barcode: str | None = None
    price: Decimal = Field(default=Decimal("0"), ge=0)
    min_stock: int = Field(default=5, ge=0)
    strips_per_box: int | None = Field(default=None, ge=1)


class DrugCreate(DrugBase):
    name_en: str = Field(min_length=1, max_length=255)


class DrugUpdate(BaseModel):
    name_ar: str | None = None
    active_ingredient: str | None = None
    manufacturer: str | None = None
    barcode: str | None = None
    price: Decimal | None = Field(default=None, ge=0)
    min_stock: int | None = Field(default=None, ge=0)
    strips_per_box: int | None = Field(default=None, ge=1)
    active: bool | None = None


class DrugOut(ORM, DrugBase):
    id: int
    name_en: str
    active: bool


class PurchaseLineIn(BaseModel):
    drug_id: int
    qty: int = Field(gt=0)
    batch_no: str = "-"
    expiry: str = Field(pattern=r"^\d{4}-\d{2}(-\d{2})?$", description="YYYY-MM")
    cost: Decimal = Field(gt=0)
    sell_price: Decimal | None = Field(default=None, ge=0)


class PurchaseIn(BaseModel):
    supplier: str = Field(min_length=1)
    supplier_invoice_no: str = ""
    invoice_date: date | None = None
    lines: list[PurchaseLineIn] = Field(min_length=1)


class PurchaseOut(ORM):
    id: int
    ref: str
    supplier_invoice_no: str
    invoice_date: date
    total: Decimal
    created_at: datetime


class SaleLineIn(BaseModel):
    drug_id: int
    qty: int = Field(gt=0)
    unit_price: Decimal | None = Field(default=None, ge=0, description="Defaults to the drug price")


class SaleIn(BaseModel):
    lines: list[SaleLineIn] = Field(min_length=1)
    discount_pct: Decimal = Field(default=Decimal("0"), ge=0, le=100)
    customer: str = ""


class MovementOut(ORM):
    id: int
    created_at: datetime
    type: str
    drug_id: int
    batch_id: int
    qty: int
    unit_price: Decimal
    unit_cost: Decimal
    ref: str
    party: str
    note: str
    sale_id: int | None
    returns_movement_id: int | None


class SaleOut(ORM):
    id: int
    ref: str
    customer: str
    discount_pct: Decimal
    gross_total: Decimal
    net_total: Decimal
    created_at: datetime


class SaleDetail(SaleOut):
    lines: list[MovementOut]


class CustomerReturnIn(BaseModel):
    sale_movement_id: int
    qty: int = Field(gt=0)


class SupplierReturnIn(BaseModel):
    batch_id: int
    qty: int = Field(gt=0)
    supplier: str = ""
    note: str = ""


class AdjustIn(BaseModel):
    batch_id: int
    new_qty: int = Field(ge=0)
    reason: str = Field(min_length=1)


class BatchOut(ORM):
    id: int
    drug_id: int
    batch_no: str
    expiry: date
    qty_on_hand: int
    cost_price: Decimal


class StockRow(BaseModel):
    drug: DrugOut
    qty: int
    next_expiry: date | None
    cost_value: Decimal
    low: bool


class LowStockRow(BaseModel):
    drug: DrugOut
    qty: int


class AlertsOut(BaseModel):
    expired: list[BatchOut]
    near_expiry: list[BatchOut]
    low_stock: list[LowStockRow]


class DailyReport(BaseModel):
    date: date
    revenue: Decimal
    cost: Decimal
    profit: Decimal
    invoices: int
