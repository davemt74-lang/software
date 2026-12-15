#!/usr/bin/env bash
set -euo pipefail

# Immutable monthly Linux x64 release. Check the compressed bytes on every
# restore, and never run binaries directly out of a cache.
release=autobuild-2026-11-30-12-45
bundle=ffmpeg-n8.1.3-1018-g945159fc5b-linux64-gpl-8.1
sha=3bd3f0fbc19de29dc1ab395ca8539cd4f202d6a95be6a7ff7a8e2ddb966f92da
url="https://github.com/FFmpeg-Builds/FFmpeg-Builds/releases/download/$release/$bundle.tar.xz"
work=$(mktemp -d "${RUNNER_TEMP:?}/vp3-media.XXXXXXXX")

# Checking only for the commands misses broken shared libraries and builds
# without libx264. Use the same video, audio and probe path as the export tests.
check_pair() {
    timeout 10 "$1" -nostdin -v error -y -f lavfi -i color=s=64x64:r=24:d=0.5 \
        -f lavfi -i anullsrc=r=48000:cl=stereo -t 0.5 -c:v libx264 -threads 1 \
        -pix_fmt yuv420p -c:a aac "$work/test.mp4" || return 1
    timeout 10 "$2" -v error -show_entries stream=codec_name,r_frame_rate,nb_frames \
        -of json "$work/test.mp4" | python3 -c '
import json, sys
video, audio = json.load(sys.stdin)["streams"]
sys.exit(0 if (video["codec_name"], video["r_frame_rate"], video["nb_frames"], audio["codec_name"])
              == ("h264", "24/1", "12", "aac") else 1)'
}

publish_pair() {
    printf 'VP3_VIDEO_FFMPEG=%s\nVP3_VIDEO_FFPROBE=%s\n' "$1" "$2" >> "${GITHUB_ENV:?}"
}

if [[ ${1:-} == probe ]]; then
    trap 'rm -rf "$work"' EXIT
    if encoder=$(type -P ffmpeg) && probe=$(type -P ffprobe) && check_pair "$encoder" "$probe"; then
        publish_pair "$encoder" "$probe"
        echo 'ready=true' >> "${GITHUB_OUTPUT:?}"
        echo 'Using working FFmpeg and FFprobe from the runner.'
    else
        printf 'ready=false\ncache_key=vp3-ffmpeg-linux-x64-%s\n' "$sha" >> "${GITHUB_OUTPUT:?}"
    fi
    exit 0
fi

[[ ${1:-} == install && $(uname -sm) == "Linux x86_64" ]] || exit 1
archive="$RUNNER_TEMP/vp3-ffmpeg/ffmpeg.tar.xz"
verify_archive() {
    printf '%s  %s\n' "$sha" "$1" | sha256sum --check --status
}
if [[ -f "$archive" ]] && verify_archive "$archive"; then
    echo 'Using verified FFmpeg archive from cache.'
else
    mkdir -p "$(dirname "$archive")"
    echo "Fetching FFmpeg $release with a 90 second download limit."
    timeout 90 curl -fsSL --proto '=https' --proto-redir '=https' --connect-timeout 8 \
        --max-time 40 --retry 1 --retry-delay 1 --retry-all-errors "$url" -o "$work/download"
    verify_archive "$work/download" || { echo 'FFmpeg checksum mismatch' >&2; exit 1; }
    mv -f "$work/download" "$archive"
fi
tar -xJf "$archive" -C "$work" --strip-components=2 --no-same-owner \
    "$bundle/bin/ffmpeg" "$bundle/bin/ffprobe"
check_pair "$work/ffmpeg" "$work/ffprobe"
publish_pair "$work/ffmpeg" "$work/ffprobe"
