from fastapi import APIRouter, Depends, Query
from sqlalchemy.orm import Session

from ...application import catalog_service
from .. import deps, schemas

router = APIRouter(prefix="/drugs", tags=["catalog"])


@router.get("", response_model=list[schemas.DrugOut])
def search(q: str = "", limit: int = Query(30, le=100), offset: int = 0,
           db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return catalog_service.search(db, q, limit, offset)


@router.get("/by-barcode/{code}", response_model=schemas.DrugOut)
def by_barcode(code: str, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return catalog_service.by_barcode(db, code)


@router.get("/{drug_id}", response_model=schemas.DrugOut)
def get(drug_id: int, db: Session = Depends(deps.get_db), _=Depends(deps.ANY)):
    return catalog_service.get(db, drug_id)


@router.post("", response_model=schemas.DrugOut, status_code=201)
def create(body: schemas.DrugCreate, db: Session = Depends(deps.get_db), _=Depends(deps.PHARMACIST)):
    return catalog_service.create(db, **body.model_dump())


@router.patch("/{drug_id}", response_model=schemas.DrugOut)
def update(drug_id: int, body: schemas.DrugUpdate, db: Session = Depends(deps.get_db),
           _=Depends(deps.PHARMACIST)):
    return catalog_service.update(db, drug_id, **body.model_dump(exclude_unset=True))
