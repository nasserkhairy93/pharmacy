from sqlalchemy import select
from sqlalchemy.orm import Session

from ..domain.enums import Role
from ..domain.errors import AuthFailed, Conflict, ValidationFailed
from ..infrastructure.models import User
from ..infrastructure.security import create_token, hash_password, verify_password


def login(db: Session, username: str, password: str) -> str:
    user = db.execute(select(User).where(User.username == username)).scalar_one_or_none()
    if not user or not user.active or not verify_password(password, user.password_hash):
        raise AuthFailed("Wrong username or password")
    return create_token(user.id, user.role)


def create_user(db: Session, username: str, password: str, role: Role, full_name: str = "") -> User:
    if len(password) < 8:
        raise ValidationFailed("Password must be at least 8 characters")
    if db.execute(select(User).where(User.username == username)).scalar_one_or_none():
        raise Conflict("Username already exists")
    user = User(username=username, password_hash=hash_password(password), role=role.value, full_name=full_name)
    db.add(user)
    db.flush()
    return user


def bootstrap_admin(db: Session, username: str, password: str) -> bool:
    """Create the first admin when there are no users. Returns True if one was created."""
    if not password or db.execute(select(User.id).limit(1)).first():
        return False
    create_user(db, username, password, Role.ADMIN, "Administrator")
    return True
