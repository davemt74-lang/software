"""Independent sequential MPEG decoding for generated markers. Linux QA only."""
import ctypes as c

import numpy as np


def _bind():
    lib = c.CDLL("libmpg123.so.0")
    void, number, size, rate = c.c_void_p, c.c_int, c.c_size_t, c.c_long
    # Describe all pointers explicitly. A handle must never be truncated to int.
    for name, result, args in (
        ("init", number, []), ("new", void, [c.c_char_p, c.POINTER(number)]),
        ("open_feed", number, [void]), ("feed", number, [void, c.c_char_p, size]),
        ("getformat", number, [void, c.POINTER(rate), c.POINTER(number), c.POINTER(number)]),
        ("read", number, [void, void, size, c.POINTER(size)]), ("delete", None, [void]),
    ):
        fn = getattr(lib, "mpg123_"+name)
        fn.argtypes, fn.restype = args, result
    if lib.mpg123_init() != 0:
        raise RuntimeError("libmpg123 initialization failed")
    return lib


_MPEG = _bind()


def sequential(raw, detail):
    """Decode the entire fixture without using its seek table or PyAV."""
    rate, channels, frames, head, tail, _ = detail
    if not (0 < len(raw) <= 8 << 20 and 1 <= frames <= 10000 and channels in (1, 2)):
        raise ValueError("outside marker corpus")
    handle = _MPEG.mpg123_new(None, None)
    if not handle:
        raise RuntimeError("decoder unavailable")
    try:
        if _MPEG.mpg123_open_feed(handle) or _MPEG.mpg123_feed(handle, raw, len(raw)):
            raise ValueError("feed")
        buffer = c.create_string_buffer(65536)
        decoded = bytearray()
        count = c.c_size_t()
        hz, n, kind = c.c_long(), c.c_int(), c.c_int()
        while True:
            status = _MPEG.mpg123_read(handle, buffer, len(buffer), c.byref(count))
            if status == -11:  # MPG123_NEW_FORMAT
                if _MPEG.mpg123_getformat(handle, c.byref(hz), c.byref(n), c.byref(kind)):
                    raise ValueError("format")
                if (hz.value, n.value, kind.value) != (rate, channels, 208):  # signed 16-bit PCM
                    raise ValueError("unexpected PCM format")
            elif status not in (0, -10, -12):
                raise ValueError("decoder error")
            decoded.extend(buffer.raw[:count.value])
            if len(decoded) > 2*frames*1152*channels:
                raise ValueError("decoder overrun")
            if status in (-10, -12):
                break
            if not count.value and status != -11:
                raise ValueError("decoder stalled")
    finally:
        _MPEG.mpg123_delete(handle)
    if len(decoded) != 2*frames*1152*channels:
        raise ValueError("decoder length")
    return np.frombuffer(decoded, dtype=np.int16).reshape(-1, channels)[head:frames*1152-tail].astype(np.int32)
