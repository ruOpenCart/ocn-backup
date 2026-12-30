"""Prepare isolated release fixtures without modifying RE or theme artifacts."""
from pathlib import Path, PurePosixPath
import hashlib, tarfile, zipfile
base = Path(__file__).resolve().parent
ocn = base.parents[1]

def verify(path):
    digest = hashlib.sha256(path.read_bytes()).hexdigest()
    if digest != Path(str(path)+'.sha256').read_text().split()[0]:
        raise ValueError(path.name)
    print(path.name, digest)

verify(ocn/'theme/dist/ocn_theme_ai_simple.ocmod.zip')
for name, version in [('re5', '5'), ('re6', '6-preview-catalog')]:
    path = ocn/'re/dist'/f'opencart-4.1.0.4.RE{version}.zip'
    verify(path)
    if name == 're6':
        with zipfile.ZipFile(path) as src:
            updater=src.read('upload/system/storage/marketplace/ocn_updater.ocmod.zip')
            if hashlib.sha256(updater).hexdigest() != '95c1f2ecdbebee8249f5a48ddf01e9b75224d42b341e13ab2d0217ab391087bf':
                raise ValueError('Updater version')
            (base/'screens'/'rc160-updater.zip').write_bytes(updater)
    with zipfile.ZipFile(path) as src, tarfile.open(base/'screens'/f'beta160-{name}.tar','w') as out:
        for item in src.infolist():
            if not item.filename.startswith('upload/') or '..' in PurePosixPath(item.filename).parts:
                continue
            entry = tarfile.TarInfo(item.filename)
            if item.is_dir():
                entry.type = tarfile.DIRTYPE
                entry.mode = 0o755
                out.addfile(entry)
            else:
                entry.size = item.file_size
                with src.open(item) as stream:
                    out.addfile(entry, stream)
