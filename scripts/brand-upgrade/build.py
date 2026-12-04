"""Build from the immutable 2026-11-11 package and the tested SmartRoute Git tree.
Requires Python 3.10+, Git and PHP 8. Does not read the working site's configuration.
"""
import argparse
import gzip
import hashlib
import io
import json
import re
import subprocess
import tarfile
import tempfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = HERE.parents[1]
ARCHIVE_SHA = "d5313c8c1cf18631d582beb2e3bdf1341259b3935b7ff3ad480b95c431914875"
REV = "6547c03f426a13ce81141f489eb7cafe19566c2f"
REF = "34915037b67bde56cc5f19899165d3f0e6616aaf"
BASES = [REF, "7ee13f4d18b17f623c672e75f433bb70f0f6d13b", "7f1c705fbb4d550ea3347542fe20aefb08f6e989"]
NAME = "jiuxiang-app-backend-upgrade"
FIX = ["app/Services/SmartRoute/BehaviorTrustScorer.php",
       "app/Services/SmartRoute/TelemetryIngestService.php",
       "app/Http/Controllers/V1/Admin/SmartRouteController.php",
       "resources/views/admin/smart-route.blade.php",
       "database/migrations/2026_12_05_000001_add_smartroute_probe_review.php"]
OMIT = "database/migrations/2026_10_17_000001_backfill_v2node_ingress_names.php"
TOOLS = ["README-UPGRADE.txt", "upgrade_jiuxiang_app_backend.sh", "upgrade-helper.php", "plan.php", "merge.php"]


def sha(data):
    return hashlib.sha256(data).hexdigest()


def encode(value):
    return (json.dumps(value, indent=2, ensure_ascii=False) + "\n").encode()


def git(*args):
    return subprocess.check_output(["git", "-C", str(REPO), *args])


def blob(rev, path):
    return git("show", f"{rev}:{path}")


def put(root, path, data):
    dest = root / path
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_bytes(data)


def known_hashes(names):
    # Read committed blobs, never the developer's dirty tree or deployed site.
    by_path = {name: set() for name in names}
    seen = {}
    with subprocess.Popen(["git", "-C", str(REPO), "cat-file", "--batch"],
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE) as cat:
        for rev in BASES:
            for row in git("ls-tree", "-rz", rev).split(b"\0"):
                if not row:
                    continue
                meta, path = row.split(b"\t", 1)
                mode, _, oid = meta.split()
                name = path.decode("utf-8")
                if name not in by_path or mode not in (b"100644", b"100755"):
                    continue
                if oid not in seen:
                    cat.stdin.write(oid + b"\n")
                    cat.stdin.flush()
                    size = int(cat.stdout.readline().split()[2])
                    data = cat.stdout.read(size)
                    if len(data) != size or cat.stdout.read(1) != b"\n":
                        raise RuntimeError("Invalid git blob")
                    seen[oid] = sha(data.replace(b"\r\n", b"\n"))
                by_path[name].add(seen[oid])
        cat.stdin.close()
    return by_path


def assemble(original, work, release):
    archive = original.read_bytes()
    if sha(archive) != ARCHIVE_SHA:
        raise RuntimeError("Wrong base archive checksum")
    before = {}
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        for member in tar:
            if not member.isfile():
                continue
            path = member.name.removeprefix("./").removeprefix(NAME + "/")
            if not re.fullmatch(r"[a-zA-Z0-9_./@+-]+", path) or any(
                p in ("", ".", "..") for p in path.split("/")
            ):
                raise ValueError(path)
            before[path] = tar.extractfile(member).read()
    old = json.loads(before["manifest.json"])
    if len(old["files"]) != 430:
        raise ValueError("Unexpected previous manifest")
    payload = {p: before["payload/" + p] for p in old["files"]}
    known = known_hashes([*payload, FIX[-1]])
    for p, data in payload.items():
        known[p].add(sha(data.replace(b"\r\n", b"\n")))
    result = {}
    # Apply the same conservative merge to the previous release, retaining the
    # old full package's independent authentication and site-management updates.
    for p in FIX:
        put(work, "input/payload/" + p, blob(REV, p))
        if p != FIX[-1]:
            put(work, "site/" + p, payload[p])
            data = blob(REF, p)
            put(work, "input/reference/" + p, data)
            result["reference/" + p] = data
    subprocess.run(["php", str(HERE / "merge.php"), f"--site={work / 'site'}",
                    f"--package={work / 'input'}", f"--output={work / 'merged'}"], check=True)
    for p in FIX:
        payload[p] = (work / "merged" / p).read_bytes()
    for p in ["app/Console/Commands/V2boardInstall.php", "app/Console/Commands/V2boardUpdate.php",
              "database/schema/app-smartroute.sql"]:
        base = blob(REF, p)
        if payload[p].replace(b"\r\n", b"\n") != base:
            raise RuntimeError("Review additional previous release changes in " + p)
        payload[p] = blob(REV, p)
    # The earlier full install seeded a copy of the source's policy, overriding
    # target PHP/env defaults even for settings absent from the database.
    # Keep the schema migration but leave existing policy and defaults alone.
    install = "database/migrations/2026_09_10_000001_install_app_smartroute.php"
    data = payload[install].replace(b"\r\n", b"\n")
    start = data.index(b"        // Seed the source")
    end = data.index(b"\n    }\n", start)
    payload[install] = data[:start] + b"        // Retain the site's settings and runtime defaults.\n" + data[end:]
    payload["database/schema/app-smartroute-settings.json"] = b"[]\n"
    # Leave even intentionally empty site ingress names alone. Retain the old
    # migration file for other tooling, but do not execute it in this installer.
    ingress = "database/migrations/2026_10_09_000001_add_server_name_to_sr_ingress_map.php"
    data = payload[ingress].replace(b"\r\n", b"\n")
    start = data.index(b"        $serverTables = [")
    end = data.index(b"\n    }\n", start)
    payload[ingress] = (data[:start] + b"        // Preserve all site mapping values.\n" + data[end:]).replace(
        b"and backfill existing mappings", b"without changing existing mappings")
    migrations = before["migrations.txt"].decode().splitlines()
    migrations.remove(OMIT)
    migrations.append(FIX[-1])
    result["migrations.txt"] = ("\n".join(migrations) + "\n").encode()
    contract = json.loads(before["schema-contract.json"])
    contract["installed_tables"]["v2_sr_device_profiles"].extend(["probe_reviewed_at", "manual_ban_until"])
    result["schema-contract.json"] = encode(contract)
    deps = json.loads(before["composer-required.json"])
    # The full release only uses the public YAML parse/parseFile/dump APIs.
    # Accept the tested 6.4 line without changing the site's Composer files.
    deps["packages"]["symfony/yaml"] = "^4.3 || ~6.4.51"
    result["composer-required.json"] = encode(deps)
    for p in sorted(payload):
        known[p].add(sha(payload[p].replace(b"\r\n", b"\n")))
        result["payload/" + p] = payload[p]
    for name in TOOLS:
        result[name] = (HERE / name).read_bytes().replace(b"\r\n", b"\n")
    result["manifest.json"] = encode({
        "format": 1, "release": release, "previous_release": old["release"],
        "previous_archive_sha256": ARCHIVE_SHA, "source_commit": REV, "default_scope": "fix",
        "files": sorted(payload), "fix_files": FIX, "baseline_commits": BASES,
        "sha256": {p: sha(payload[p]) for p in sorted(payload)},
        "known_sources": {p: sorted(known[p]) for p in sorted(payload)},
    })
    result["checksums.sha256"] = "".join(f"{sha(data)}  {p}\n" for p, data in sorted(result.items())).encode()
    return result


def build(original, out, release):
    if not re.fullmatch(r"[A-Za-z0-9][a-zA-Z0-9_.-]*", release) or out.exists():
        raise ValueError("Invalid release or existing output directory")
    with tempfile.TemporaryDirectory() as temp:
        files = assemble(original, Path(temp), release)
    out.mkdir(parents=True)
    gz = out / f"{NAME}-{release}.tar.gz"
    with gz.open("xb") as raw, gzip.GzipFile(filename="", mode="wb", fileobj=raw, mtime=0, compresslevel=6) as stream:
        with tarfile.open(fileobj=stream, mode="w|", format=tarfile.GNU_FORMAT) as tar:
            for path, data in sorted(files.items()):
                put(out / NAME, path, data)
                info = tarfile.TarInfo(NAME + "/" + path)
                info.mode = 0o755 if path.endswith(".sh") else 0o644
                info.size = len(data)
                tar.addfile(info, io.BytesIO(data))
    with tarfile.open(gz) as tar:
        names = set()
        for member in tar:
            path = member.name.removeprefix(NAME + "/")
            if path in names or tar.extractfile(member).read() != files[path]:
                raise RuntimeError(f"Archive verification failed: {path}")
            names.add(path)
        if names != set(files):
            raise RuntimeError("Incomplete archive")
    digest = sha(gz.read_bytes())
    (out / (gz.name + ".sha256")).write_bytes(f"{digest}  {gz.name}\n".encode())
    for name in ("README-UPGRADE.txt", "manifest.json"):
        put(out, name, files[name])
    print(f"{gz.name}  {gz.stat().st_size} bytes SHA-256 {digest}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--original", type=Path, required=True)
    parser.add_argument("--out", type=Path, required=True)
    parser.add_argument("--release", default="2026.12.05-multibrand.1")
    args = parser.parse_args()
    build(args.original, args.out, args.release)
