from alembic import context

from app.config import get_settings
from app.infrastructure import models  # noqa: F401  (registers tables)
from app.infrastructure.db import Base, make_engine

target_metadata = Base.metadata


def run() -> None:
    engine = make_engine(get_settings().database_url)
    with engine.connect() as conn:
        context.configure(connection=conn, target_metadata=target_metadata, render_as_batch=True)
        with context.begin_transaction():
            context.run_migrations()


run()
