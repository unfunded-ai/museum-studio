"""Exercise actual POSIX private storage; every path belongs to this temp fixture."""
import hashlib
import importlib.util
import io
import os
from pathlib import Path
import tempfile

source=Path(__file__).resolve().parents[1]/'public/app/import_media_store.py'
spec=importlib.util.spec_from_file_location('import_media_store',source)
store=importlib.util.module_from_spec(spec);spec.loader.exec_module(store)
if os.name!='posix':
    print('POSIX descriptor storage scenarios require Linux.')
    raise SystemExit(0)
with tempfile.TemporaryDirectory(prefix='museum-private-import-') as temporary:
    root=Path(temporary);root.chmod(0o700)
    data=b'isolated storage test bytes';digest=hashlib.sha256(data).hexdigest()
    relative='1/artworks/2/'+('a'*40)+'.png'
    assert store.store(str(root),relative,digest,io.BytesIO(data))['size']==len(data)
    assert store.store(str(root),relative,digest)['sha256']==digest
    def reject(callback):
        try: callback()
        except (ValueError,OSError): return
        raise AssertionError('Unsafe storage operation was accepted')
    reject(lambda:store.store(str(root),'../outside.png',digest,io.BytesIO(data)))
    reject(lambda:store.store(str(root),relative,hashlib.sha256(b'replacement').hexdigest(),io.BytesIO(b'replacement')))
    path=root/relative;other=path.with_name('b'*40+'.png');os.link(path,other)
    reject(lambda:store.store(str(root),relative,digest));other.unlink()
    path.unlink();path.symlink_to(root/'outside')
    reject(lambda:store.store(str(root),relative,digest,io.BytesIO(data)))
    path.unlink();directory=path.parent;directory.rmdir();directory.symlink_to(root,target_is_directory=True)
    reject(lambda:store.store(str(root),relative,digest,io.BytesIO(data)))
print('POSIX private image write/read, digest, traversal, replacement, hardlink and symlink checks passed.')
