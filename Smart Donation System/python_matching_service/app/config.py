"""Environment-based configuration for SmartDonation Semantic Matching Service."""

from functools import lru_cache
from pathlib import Path
from pydantic_settings import BaseSettings, SettingsConfigDict


BASE_DIR = Path(__file__).resolve().parent.parent


class Settings(BaseSettings):
    """Application settings loaded from environment variables / .env."""

    model_config = SettingsConfigDict(
        env_file=str(BASE_DIR / ".env"),
        env_file_encoding="utf-8",
        extra="ignore",
    )

    db_host: str = "127.0.0.1"
    db_port: int = 3306
    db_name: str = "smart_donation"
    db_user: str = "root"
    db_password: str = ""
    db_charset: str = "utf8mb4"

    ontology_path: str = "ontology/smart_donation.rdf"
    api_host: str = "127.0.0.1"
    api_port: int = 8000
    log_level: str = "INFO"
    reasoner_timeout_seconds: int = 30

    @property
    def resolved_ontology_path(self) -> Path:
        path = Path(self.ontology_path)
        if not path.is_absolute():
            path = BASE_DIR / path
        return path.resolve()


@lru_cache
def get_settings() -> Settings:
    return Settings()
