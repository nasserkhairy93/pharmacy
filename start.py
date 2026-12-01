#!/usr/bin/env python3
"""One-command local run (Windows, macOS, Linux). Needs Python 3.10+.

    python start.py

First run: creates .venv, installs packages, creates a local SQLite database, loads the drug catalog,
creates the admin user, and opens the app at http://localhost:8000
"""
import os
import secrets
import subprocess
import sys
import venv
import webbrowser
from pathlib import Path

ROOT = Path(__file__).resolve().parent
BACKEND = ROOT / "backend"
VENV = ROOT / ".venv"
ENV_FILE = ROOT / ".local.env"
PORT = os.environ.get("PORT", "8000")


def main() -> None:
    sys.stdout.reconfigure(line_buffering=True)
    if sys.version_info < (3, 10):
        sys.exit("Python 3.10 or newer is required.")
    py = VENV / ("Scripts/python.exe" if os.name == "nt" else "bin/python")
    if not py.exists():
        print("Creating virtual environment ...")
        venv.create(VENV, with_pip=True)
    marker = VENV / ".installed"
    req = BACKEND / "requirements.txt"
    if not marker.exists() or marker.stat().st_mtime < req.stat().st_mtime:
        print("Installing packages (first run only, about a minute) ...")
        subprocess.check_call([str(py), "-m", "pip", "install", "-q", "-r", str(req)])
        marker.touch()

    first_run = not ENV_FILE.exists()
    if first_run:
        ENV_FILE.write_text(f"SECRET_KEY={secrets.token_hex(32)}\nADMIN_PASSWORD={secrets.token_urlsafe(9)}\n")
    cfg = dict(line.split("=", 1) for line in ENV_FILE.read_text().split() if "=" in line)

    env = dict(os.environ)
    env.setdefault("PHARMACY_DATABASE_URL", f"sqlite:///{(ROOT / 'pharmacy.db').as_posix()}")
    env.setdefault("PHARMACY_SECRET_KEY", cfg["SECRET_KEY"])
    env.setdefault("PHARMACY_BOOTSTRAP_ADMIN_PASSWORD", cfg["ADMIN_PASSWORD"])

    def run(*args):
        subprocess.check_call([str(py), *args], cwd=BACKEND, env=env)

    run("-m", "alembic", "upgrade", "head")
    run("-m", "scripts.import_catalog")
    if first_run:
        print("\n" + "=" * 50)
        print(" Login:     admin")
        print(f" Password:  {cfg['ADMIN_PASSWORD']}")
        print(f" (saved in {ENV_FILE.name}, keep it safe)")
        print("=" * 50 + "\n")
    url = f"http://localhost:{PORT}"
    print(f"Open {url}  (Ctrl+C to stop)")
    try:
        webbrowser.open(url)
    except Exception:
        pass
    run("-m", "uvicorn", "app.main:app", "--host", "127.0.0.1", "--port", PORT)


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass
