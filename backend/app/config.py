from functools import lru_cache

from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=".env", env_prefix="PHARMACY_", extra="ignore")

    database_url: str = "sqlite:///./pharmacy.db"
    secret_key: str = "change-me-in-production"
    access_token_minutes: int = 60 * 12
    cors_origins: str = "*"
    # First admin, created on startup only when the users table is empty.
    bootstrap_admin_username: str = "admin"
    bootstrap_admin_password: str = ""
    near_expiry_days: int = 90


@lru_cache
def get_settings() -> Settings:
    return Settings()
