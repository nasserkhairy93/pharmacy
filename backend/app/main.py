from contextlib import asynccontextmanager
from pathlib import Path

from sqlalchemy.exc import IntegrityError
from fastapi import FastAPI, Request
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import JSONResponse
from fastapi.staticfiles import StaticFiles

from .api.routers import auth, catalog, purchases, sales, stock
from .application import auth_service
from .config import get_settings
from .domain.errors import DomainError
from .infrastructure import db as dbmod


@asynccontextmanager
async def lifespan(app: FastAPI):
    s = get_settings()
    with dbmod.SessionLocal() as session:
        try:
            if auth_service.bootstrap_admin(session, s.bootstrap_admin_username, s.bootstrap_admin_password):
                session.commit()
        except IntegrityError:  # two server processes (computer + phone) started together: the other one made the admin
            session.rollback()
    yield


def create_app() -> FastAPI:
    app = FastAPI(title="Pharmacy System API", version="1.0.0", lifespan=lifespan)
    origins = [o.strip() for o in get_settings().cors_origins.split(",")]
    app.add_middleware(CORSMiddleware, allow_origins=origins, allow_methods=["*"], allow_headers=["*"])

    @app.exception_handler(DomainError)
    async def domain_error(_: Request, exc: DomainError):
        return JSONResponse(status_code=exc.status, content={"error": exc.code, "detail": exc.message})

    @app.get("/health", tags=["meta"])
    def health():
        return {"status": "ok"}

    for r in (auth.router, catalog.router, purchases.router, sales.router, stock.router):
        app.include_router(r, prefix="/api/v1")
    frontend = Path(__file__).resolve().parents[2] / "frontend"
    if frontend.is_dir():  # the Arabic web screens are served from the same address as the API
        app.mount("/", StaticFiles(directory=frontend, html=True), name="frontend")
    return app


app = create_app()
