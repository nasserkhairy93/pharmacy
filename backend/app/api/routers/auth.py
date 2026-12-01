from fastapi import APIRouter, Depends
from fastapi.security import OAuth2PasswordRequestForm
from sqlalchemy import select
from sqlalchemy.orm import Session

from ...application import auth_service
from ...infrastructure.models import User
from .. import deps, schemas

router = APIRouter(tags=["auth"])


@router.post("/auth/login", response_model=schemas.Token)
def login(form: OAuth2PasswordRequestForm = Depends(), db: Session = Depends(deps.get_db)):
    return schemas.Token(access_token=auth_service.login(db, form.username, form.password))


@router.get("/auth/me", response_model=schemas.UserOut)
def me(user: User = Depends(deps.current_user)):
    return user


@router.post("/users", response_model=schemas.UserOut, status_code=201)
def create_user(body: schemas.UserCreate, db: Session = Depends(deps.get_db), _=Depends(deps.ADMIN)):
    return auth_service.create_user(db, body.username, body.password, body.role, body.full_name)


@router.get("/users", response_model=list[schemas.UserOut])
def list_users(db: Session = Depends(deps.get_db), _=Depends(deps.ADMIN)):
    return db.execute(select(User).order_by(User.id)).scalars().all()
