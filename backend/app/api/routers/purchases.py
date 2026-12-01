from fastapi import APIRouter, Depends
from sqlalchemy import select
from sqlalchemy.orm import Session

from ...application import purchasing_service, reports_service
from ...infrastructure.models import Purchase, User
from .. import deps, schemas

router = APIRouter(prefix="/purchases", tags=["purchases"])


@router.post("", response_model=schemas.PurchaseOut, status_code=201)
def create(body: schemas.PurchaseIn, db: Session = Depends(deps.get_db), user: User = Depends(deps.PHARMACIST)):
    return purchasing_service.create_purchase(
        db, user, body.supplier, body.supplier_invoice_no,
        body.invoice_date or reports_service.local_today(), [l.model_dump() for l in body.lines])


@router.get("", response_model=list[schemas.PurchaseOut])
def list_(limit: int = 50, db: Session = Depends(deps.get_db), _=Depends(deps.PHARMACIST)):
    return db.execute(select(Purchase).order_by(Purchase.id.desc()).limit(min(limit, 200))).scalars().all()
