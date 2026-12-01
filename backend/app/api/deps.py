from typing import Iterator

from fastapi import Depends
from fastapi.security import OAuth2PasswordBearer
from sqlalchemy.orm import Session

from ..domain.enums import Role
from ..domain.errors import AuthFailed, Forbidden
from ..infrastructure import db as dbmod
from ..infrastructure.models import User
from ..infrastructure.security import decode_token

oauth2 = OAuth2PasswordBearer(tokenUrl="/api/v1/auth/login")


def get_db() -> Iterator[Session]:
    """One transaction per request: commit on success, roll back on any error."""
    session = dbmod.SessionLocal()
    try:
        yield session
        session.commit()
    except Exception:
        session.rollback()
        raise
    finally:
        session.close()


def current_user(token: str = Depends(oauth2), db: Session = Depends(get_db)) -> User:
    claims = decode_token(token)
    user = db.get(User, int(claims["sub"]))
    if not user or not user.active:
        raise AuthFailed("User is disabled")
    return user


def require(*roles: Role):
    allowed = {r.value for r in roles} | {Role.ADMIN.value}

    def dep(user: User = Depends(current_user)) -> User:
        if user.role not in allowed:
            raise Forbidden("Your role cannot do this")
        return user

    return dep


ANY = require(Role.CASHIER, Role.PHARMACIST)
PHARMACIST = require(Role.PHARMACIST)
ADMIN = require()
