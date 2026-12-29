// Private playback only. A fresh instance owns each verified seek window.
// Use Layer III only and return interleaved float PCM at the signed rate.
#define MINIMP3_NO_SIMD
#define MINIMP3_ONLY_MP3
#define MINIMP3_FLOAT_OUTPUT
#define MINIMP3_IMPLEMENTATION
#include "minimp3.h"

static mp3dec_t state;
static unsigned char packet[1048576];
static float pcm[MINIMP3_MAX_SAMPLES_PER_FRAME];

unsigned char *input(void) { return packet; }
float *output(void) { return pcm; }

int frame(unsigned offset, unsigned size, int rate, int channels) {
    if (size > sizeof(packet) || offset >= size) return 0;
    mp3dec_frame_info_t info = {0};
    int n = mp3dec_decode_frame(&state, packet + offset, size - offset, pcm, &info);
    if (n != 1152 || info.frame_offset != 0 || info.layer != 3 ||
        info.hz != rate || info.channels != channels) return 0;
    return info.frame_bytes;
}

// The only external symbol with -mbulk-memory is the three-byte tag comparison.
int memcmp(const void *left, const void *right, size_t n) {
    const unsigned char *a = left, *b = right;
    for (size_t i = 0; i < n; i++)
        if (a[i] != b[i]) return a[i] - b[i];
    return 0;
}
