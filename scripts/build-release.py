"""Build a cumulative installer without Git metadata or machine-local files."""
from pathlib import Path
import hashlib
import io
import json
import re
import sys
import tarfile

root = Path(__file__).resolve().parent.parent
version = (root / 'VERSION').read_text().strip()
if not re.fullmatch(r'\d+\.\d+\.\d+', version):
    raise SystemExit('Invalid release version')
if json.loads((root / 'PACKAGE.json').read_text())['version'] != version:
    raise SystemExit('PACKAGE.json and VERSION differ')
output = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else root.parent / f'printpilot-{version}.tar.gz'
files = [root / name for name in ['VERSION', 'PACKAGE.json', 'README.md', 'CHANGELOG.md', 'LICENSE', 'install.sh']]
for directory in ['app', 'scripts', 'tests']:
    files.extend(p for p in (root / directory).rglob('*') if p.is_file()
                 and '__pycache__' not in p.parts and p.suffix not in ['.pyc', '.pyo'])
files = sorted(files)
if any(p.is_symlink() for p in files):
    raise SystemExit('Release files must not be symlinks')
manifest = ''.join(hashlib.sha256(p.read_bytes()).hexdigest() + '  ./' + p.relative_to(root).as_posix() + '\n' for p in files)
(root / 'MANIFEST.sha256').write_bytes(manifest.encode())
files.append(root / 'MANIFEST.sha256')
prefix = f'printpilot-{version}'
output.parent.mkdir(parents=True, exist_ok=True)
with tarfile.open(output, 'w:gz') as archive:
    for p in files:
        content = p.read_bytes()
        info = tarfile.TarInfo(prefix + '/' + p.relative_to(root).as_posix())
        info.size = len(content)
        info.mode = 0o755 if content.startswith(b'#!') else 0o644
        archive.addfile(info, io.BytesIO(content))
with tarfile.open(output) as archive:
    for line in manifest.splitlines():
        digest, name = line.split('  ./', 1)
        if hashlib.sha256(archive.extractfile(prefix + '/' + name).read()).hexdigest() != digest:
            raise SystemExit('Archive integrity check failed: ' + name)
    assert archive.getmember(prefix + '/install.sh').mode & 0o111
Path(str(output) + '.sha256').write_bytes((hashlib.sha256(output.read_bytes()).hexdigest() + '  ' + output.name + '\n').encode())
print('Built and verified', output)
