#!/usr/bin/env python3
"""One-command local run (Windows, macOS, Linux). Needs Python 3.10+.

    python start.py            (computer only)
    python start.py --phone    (also lets a phone scan barcodes with its camera)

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


def lan_ip() -> str:
    import socket
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    try:
        s.connect(("10.255.255.255", 1))  # no packet is sent; this only picks the Wi-Fi/LAN address
        return s.getsockname()[0]
    except OSError:
        return "127.0.0.1"
    finally:
        s.close()


def make_cert(py: Path, ip: str) -> tuple[Path, Path]:
    """Self-signed certificate for the LAN address (phones need https to open the camera)."""
    d = ROOT / ".certs"
    d.mkdir(exist_ok=True)
    crt, key, ipfile = d / "cert.pem", d / "key.pem", d / "ip.txt"
    if crt.exists() and key.exists() and ipfile.exists() and ipfile.read_text() == ip:
        return crt, key
    code = (
        "import sys,datetime,ipaddress\n"
        "from cryptography import x509\n"
        "from cryptography.x509.oid import NameOID\n"
        "from cryptography.hazmat.primitives import hashes, serialization\n"
        "from cryptography.hazmat.primitives.asymmetric import rsa\n"
        "ip,crt,key=sys.argv[1:4]\n"
        "k=rsa.generate_private_key(public_exponent=65537,key_size=2048)\n"
        "n=x509.Name([x509.NameAttribute(NameOID.COMMON_NAME,'pharmacy-local')])\n"
        "now=datetime.datetime.now(datetime.timezone.utc)\n"
        "san=x509.SubjectAlternativeName([x509.DNSName('localhost'),x509.IPAddress(ipaddress.ip_address('127.0.0.1')),x509.IPAddress(ipaddress.ip_address(ip))])\n"
        "c=(x509.CertificateBuilder().subject_name(n).issuer_name(n).public_key(k.public_key()).serial_number(x509.random_serial_number())"
        ".not_valid_before(now-datetime.timedelta(days=1)).not_valid_after(now+datetime.timedelta(days=825)).add_extension(san,False).sign(k,hashes.SHA256()))\n"
        "open(crt,'wb').write(c.public_bytes(serialization.Encoding.PEM))\n"
        "open(key,'wb').write(k.private_bytes(serialization.Encoding.PEM,serialization.PrivateFormat.TraditionalOpenSSL,serialization.NoEncryption()))\n"
    )
    subprocess.check_call([str(py), "-c", code, ip, str(crt), str(key)])
    ipfile.write_text(ip)
    return crt, key


def show_qr(py: Path, url: str) -> None:
    code = "import sys,qrcode\nq=qrcode.QRCode(border=1)\nq.add_data(sys.argv[1])\nq.make()\nq.print_ascii(invert=True)\n"
    try:
        subprocess.call([str(py), "-c", code, url])
    except Exception:
        pass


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
    if "--import-stock" in sys.argv:
        i = sys.argv.index("--import-stock")
        xlsx = Path(sys.argv[i + 1]).resolve()
        extra = [a for a in sys.argv[i + 2:] if a in ("--commit",)]
        if "--fixed" in sys.argv:
            extra += ["--fixed", str(Path(sys.argv[sys.argv.index("--fixed") + 1]).resolve())]
        run("-m", "scripts.import_stock", str(xlsx), *extra)
        return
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
    phone = None
    if "--phone" in sys.argv:
        ip = lan_ip()
        crt, key = make_cert(py, ip)
        sport = os.environ.get("HTTPS_PORT", "8443")
        phone = subprocess.Popen([str(py), "-m", "uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", sport,
                                  "--ssl-keyfile", str(key), "--ssl-certfile", str(crt)], cwd=BACKEND, env=env)
        purl = f"https://{ip}:{sport}"
        print("\n" + "=" * 50)
        print(" Phone scanner: connect the phone to the SAME Wi-Fi, then open")
        print(f"   {purl}")
        print(" (or scan this code with the phone camera). The browser warns about the")
        print(" certificate: tap Advanced / Show details, then Continue. This is expected.")
        print("=" * 50)
        show_qr(py, purl)
    try:
        run("-m", "uvicorn", "app.main:app", "--host", "127.0.0.1", "--port", PORT)
    finally:
        if phone:
            phone.terminate()


if __name__ == "__main__":
    try:
        main()
    except KeyboardInterrupt:
        pass
