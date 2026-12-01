from fastapi import APIRouter, Depends
from sqlalchemy import select
from sqlalchemy.orm import Session

from ...application import reports_service, returns_service, sales_service
from ...infrastructure.models import Sale, User
from .. import deps, schemas

router = APIRouter(tags=["sales"])


@router.post("/sales", response_model=schemas.SaleDetail, status_code=201)
def create_sale(body: schemas.SaleIn, db: Session = Depends(deps.get_db), user: User = Depends(deps.ANY)):
    sale = sales_service.create_sale(db, user, [l.model_dump() for l in body.lines], body.discount_pct,
                                     body.customer, reports_service.local_today())
    return _detail(*sales_service.get_sale(db, sale.id))


@router.get("/sales", response_model=list[schemas.SaleOut])
def list_sales(limit: int = 50, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return db.execute(select(Sale).order_by(Sale.id.desc()).limit(min(limit, 200))).scalars().all()


@router.get("/sales/{sale_id}", response_model=schemas.SaleDetail)
def get_sale(sale_id: int, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return _detail(*sales_service.get_sale(db, sale_id))


@router.post("/returns/customer", response_model=schemas.MovementOut, status_code=201)
def customer_return(body: schemas.CustomerReturnIn, db: Session = Depends(deps.get_db),
                    user: User = Depends(deps.ANY)):
    return returns_service.customer_return(db, user, body.sale_movement_id, body.qty)


@router.post("/returns/supplier", response_model=schemas.MovementOut, status_code=201)
def supplier_return(body: schemas.SupplierReturnIn, db: Session = Depends(deps.get_db),
                    user: User = Depends(deps.PHARMACIST)):
    return returns_service.supplier_return(db, user, body.batch_id, body.qty, body.supplier, body.note)


def _detail(sale, moves):
    base = schemas.SaleOut.model_validate(sale).model_dump()
    return schemas.SaleDetail(**base, lines=[schemas.MovementOut.model_validate(m) for m in moves])
