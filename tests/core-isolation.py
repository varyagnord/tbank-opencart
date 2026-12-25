"""Guard the dependency direction and load two packaged cores in one PHP process."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import re

root = Path(__file__).resolve().parents[1]
source = root / "upload/system/library/tbank/Core"
for file in source.glob("*.php"):
    if re.search(r"Tbank|Tochka|DIR_SYSTEM|DB_PREFIX|\$_(GET|POST|SESSION)|curl_exec|->query\(", file.read_text(), re.I):
        raise SystemExit(f"Platform or bank dependency in {file.name}")
for file in [*root.glob("upload/*/controller/extension/payment/tbank.php"),
             root / "upload/system/library/tbank/cron_sync.php"]:
    if re.search(r"\$api->(confirm|cancel|getState|init|charge|checkOrder|getQr|sendClosingReceipt|verifyToken)\(", file.read_text()):
        raise SystemExit(f"Direct provider call in {file.name}")
with tempfile.TemporaryDirectory() as work:
    for name in ("Tbank", "Minimal"):
        target = Path(work) / name
        shutil.copytree(source, target)
        subprocess.run(["php", str(root / "scripts/assemble.php"), str(target), name], check=True)
    subprocess.run(["php", "-r", r"""
        foreach (['Tbank','Minimal'] as $name) {
            foreach (glob($name.'/*.php') as $path) require_once $path;
            $policy = 'OpenCarter\\'.$name.'\\Core\\PaymentPolicy';
            if ($policy::limits(500, 300, 50)['remaining'] !== 250) exit(1);
        }
        if (interface_exists('OpenCarter\\Acquiring\\Core\\PaymentReader', false)) exit(2);
    """], cwd=work, check=True)
print("Shared core has no platform dependencies. Two private packages loaded together.")

# Build a genuinely separate minimal bank adapter. No registration in commercial products.
import runpy
import zipfile

with tempfile.TemporaryDirectory() as work:
    package = Path(work)
    minimal = package / "source" / "system/library/minimal"
    minimal.mkdir(parents=True)
    (minimal / "Bank.php").write_text(r"""<?php
namespace Example;
use OpenCarter\Acquiring\Core;
require __DIR__ . '/Core/Provider.php';
final class Bank implements Core\PaymentCreator, Core\PaymentReader
{
    public function create(array $intent) { return $intent; }
    public function read($id) { return new Core\Observation('pending', 100, []); }
}
""")
    (package / "build.py").write_text("""def package_version(): return '1'
def compile_product(port, stage, upload, twig, product):
    assert (upload / product['library'] / 'Bank.php').exists()
""")
    builder = runpy.run_path(str(root / "scripts/build.py"))
    builder["PRODUCTS"]["minimal"] = dict(source=str(package / "source"), namespace="Minimal",
        library="system/library/minimal", bootstrap="Bank.php", ports=str(package),
        archives={"oc4": "minimal.zip"})
    result = builder["build"]("oc4", package, None, "minimal")
    with zipfile.ZipFile(result) as archive:
        if any("tbank" in name.lower() for name in archive.namelist()):
            raise RuntimeError("Other product leaked into minimal archive")
        archive.extractall(package / "unpacked")
    subprocess.run(["php", "-r", r"""
        require 'system/library/minimal/Bank.php';
        $bank = new Example\Bank();
        $provider = new OpenCarter\Minimal\Core\Provider($bank, $bank);
        if ($provider->supports('capture') || $provider->read('a')->amount() !== 100) exit(1);
    """], cwd=package / "unpacked", check=True)
