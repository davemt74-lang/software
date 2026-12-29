"""Read the disposable two-store kit with a frozen R7 checkout and its decoder."""
from pathlib import Path
import sys

home, qa = [Path(v).resolve() for v in sys.argv[1:]]
sys.path.insert(0, str(home / 'tests'))
from owned_music_r7 import Copy

for name in ['VP3', 'Stoneward', 'Later']:
    folder = qa / name
    for generation in ['snapshot.vp3t', 'current.vp3t']:
        album = Copy(*[(folder / path).read_bytes() for path in
                       ('media.vp3', 'backup.vp3b', 'secret', 'root', generation)], 0).open()
        assert not album.damaged and album.unit.hex() == (folder / 'unit').read_text()
        assert len(album.tracks) == 3
        for second in (0, 30, 45, 86, 300, 311):
            assert any(next(album.pcm(0, 48000 * second)))
        assert sum(len(frame) for frame in album.pcm(1)) == 84 * 1152 * 4
        assert next(album.pcm(0)) == next(album.pcm(2))
        print('PASS', name, generation, 'frozen R7 full verify, repeated track and PCM seeks')
