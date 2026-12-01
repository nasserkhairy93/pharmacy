from datetime import date

from fastapi import APIRouter, Depends, Query
from sqlalchemy.orm import Session

from ...application import inventory_service, reports_service
from ...config import get_settings
from ...infrastructure.models import User
from .. import deps, schemas

router = APIRouter(tags=["stock"])


@router.get("/stock", response_model=list[schemas.StockRow])
def stock(q: str = "", limit: int = Query(100, le=500), offset: int = 0,
          db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    rows = inventory_service.stock_levels(db, reports_service.local_today(), q, limit, offset)
    return [schemas.StockRow(drug=r["drug"], qty=r["qty"], next_expiry=r["next_expiry"],
                             cost_value=r["cost_value"], low=r["low"]) for r in rows]


@router.get("/stock/drugs/{drug_id}/batches", response_model=list[schemas.BatchOut])
def batches(drug_id: int, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return inventory_service.batches_for_drug(db, drug_id)


@router.get("/stock/drugs/{drug_id}/movements", response_model=list[schemas.MovementOut])
def movements(drug_id: int, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return inventory_service.movements_for_drug(db, drug_id)


@router.post("/stock/adjustments", response_model=schemas.MovementOut | None, status_code=201)
def adjust(body: schemas.AdjustIn, db: Session = Depends(deps.get_db), user: User = Depends(deps.PHARMACIST)):
    return inventory_service.adjust(db, user, body.batch_id, body.new_qty, body.reason)


@router.get("/alerts", response_model=schemas.AlertsOut)
def alerts(days: int | None = Query(None, ge=1, le=730), db: Session = Depends(deps.get_db),
           _=Depends(deps.ANY)):
    res = inventory_service.alerts(db, reports_service.local_today(), days or get_settings().near_expiry_days)
    return schemas.AlertsOut(expired=res["expired"], near_expiry=res["near_expiry"],
                             low_stock=[schemas.LowStockRow(drug=d, qty=q) for d, q in res["low_stock"]])


@router.get("/reports/daily", response_model=schemas.DailyReport)
def daily(day: date | None = None, db: Session = Depends(deps.get_db), _=Depends(deps.PHARMACIST)):
    return reports_service.daily(db, day or reports_service.local_today())
