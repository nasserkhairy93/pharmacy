import os
import tempfile

_tmp = tempfile.NamedTemporaryFile(suffix=".db", delete=False)
os.environ["PHARMACY_DATABASE_URL"] = f"sqlite:///{_tmp.name}"
os.environ["PHARMACY_SECRET_KEY"] = "test-secret-key-that-is-long-enough-123"
os.environ["PHARMACY_BOOTSTRAP_ADMIN_PASSWORD"] = "admin-password-1"

import pytest  # noqa: E402
from fastapi.testclient import TestClient  # noqa: E402

from app.infrastructure.db import Base, engine  # noqa: E402
from app.main import app  # noqa: E402


@pytest.fixture()
def client():
    Base.metadata.drop_all(engine)
    Base.metadata.create_all(engine)
    with TestClient(app) as c:  # lifespan creates the bootstrap admin
        yield c


def _login(client, username, password):
    r = client.post("/api/v1/auth/login", data={"username": username, "password": password})
    assert r.status_code == 200, r.text
    return {"Authorization": f"Bearer {r.json()['access_token']}"}


@pytest.fixture()
def admin(client):
    return _login(client, "admin", "admin-password-1")


@pytest.fixture()
def cashier(client, admin):
    client.post("/api/v1/users", json={"username": "cash", "password": "cashier-pass-1", "role": "cashier"},
                headers=admin).raise_for_status()
    return _login(client, "cash", "cashier-pass-1")


@pytest.fixture()
def drug(client, admin):
    r = client.post("/api/v1/drugs", json={"name_en": "Panadol Extra", "name_ar": "بانادول إكسترا",
                                           "price": "20.00", "min_stock": 5}, headers=admin)
    assert r.status_code == 201, r.text
    return r.json()
