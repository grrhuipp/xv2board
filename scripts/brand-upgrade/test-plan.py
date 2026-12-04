"""Run against an extracted release without an installed application or real credentials."""
import hashlib
import json
import subprocess
import sys
import tempfile
from pathlib import Path

package = Path(sys.argv[1]).resolve(strict=True)
manifest = json.loads((package / 'manifest.json').read_bytes())
paths = set(manifest['files'])
fix = set(manifest['fix_files'])
assert len(fix) == 5 and fix <= paths
assert not {'.env', 'config/v2board.php', 'config/horizon.php', 'public/assets/admin/custom.css'} & paths
assert json.loads((package/'payload/database/schema/app-smartroute-settings.json').read_bytes()) == []
assert b'2026_10_17' not in (package/'migrations.txt').read_bytes()
assert b'DB::update(' not in next((package/'payload/database/migrations').glob('2026_10_09*.php')).read_bytes()
assert b'->insert(' not in next((package/'payload/database/migrations').glob('2026_09_10*.php')).read_bytes()
for line in (package/'checksums.sha256').read_text().splitlines():
    digest, name = line.split('  ')
    assert hashlib.sha256((package/name).read_bytes()).hexdigest() == digest

with tempfile.TemporaryDirectory() as temp:
    mountfile = Path(temp)/'mounts.json'
    mount = dict(Destination='/var/www', Source='/host', RW=True, Type='bind')
    def resolve(mounts):
        mountfile.write_text(json.dumps(mounts))
        return subprocess.run(['php', str(package/'plan.php'), '--site-mount',
                               str(mountfile), '/var/www/site'], capture_output=True, text=True)
    assert resolve([mount]).stdout == '/host/site'
    assert resolve([dict(mount, RW=False)]).returncode != 0
    assert resolve([mount, dict(mount, Destination='/var/www/site/.env')]).returncode != 0
    assert resolve([dict(mount, Destination='/var/www/other')]).returncode != 0
    site = Path(temp)/'site'
    site.mkdir()
    for name in paths:
        if name.startswith(('config/', 'resources/rules/', 'resources/lang/',
                'resources/views/mail/', 'storage/')) or name.endswith('/app-smartroute-settings.json'):
            f = site/name
            f.parent.mkdir(exist_ok=True, parents=True)
            f.write_bytes(b'custom values (fixture)\n')
    def plan():
        return subprocess.run(['php', str(package/'plan.php'), str(site), str(package),
                               'full', temp], capture_output=True, text=True)
    result = plan()
    assert result.returncode == 0, result.stderr
    records = [line.split() for line in result.stdout.splitlines()]
    assert {row[3] for row in records} == paths
    for action, before, after, name in records:
        assert (action == 'keep') == (site/name).exists(), name
        assert after == manifest['sha256'][name]
    name = 'routes/web.php'
    path = site/name
    path.parent.mkdir(parents=True)
    path.write_bytes((package/'payload'/name).read_bytes() + b'\n// custom route\n')
    result = plan()
    assert result.returncode != 0 and name in result.stderr
    assert path.read_bytes().endswith(b'// custom route\n')
print('PASS archive inventory, full plan, brand data preservation and unknown-code refusal')
