#!/usr/bin/env bash
# Offline tests. Exercise the production setup with tiny local binaries and a
# fixture archive, without downloading media tools in the architecture job.
set -euo pipefail
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
export RUNNER_TEMP="$root/runner" GITHUB_OUTPUT="$root/output" GITHUB_ENV="$root/env"
export PATH="$root/bin:$PATH"
mkdir -p "$RUNNER_TEMP" "$root/bin"
setup=.github/actions/setup-ffmpeg/setup.sh
bundle=$(sed -n 's/^bundle=//p' "$setup")
cat > "$root/bin/ffmpeg" <<'SH'
#!/bin/bash
echo video > "${!#}"
SH
cat > "$root/bin/ffprobe" <<'SH'
#!/bin/bash
[[ -s ${!#} ]] || exit 1
printf '{"streams":[{"codec_name":"h264","nb_frames":"12","r_frame_rate":"%s/1"},{"codec_name":"aac"}]}\n' "${TEST_RATE:-24}"
SH
cat > "$root/bin/curl" <<'SH'
#!/bin/bash
[[ $* == *"--max-time 40"* && $* == *"--retry 1"* ]] || exit 2
echo request >> "$RUNNER_TEMP/requests"
cp "$RUNNER_TEMP/source" "${!#}"
SH
chmod +x "$root"/bin/*
mkdir "$root/$bundle"
cp -r "$root/bin" "$root/$bundle/"
tar -cJf "$RUNNER_TEMP/source" -C "$root" "$bundle"
digest=$(sha256sum "$RUNNER_TEMP/source" | cut -d' ' -f1)
sed "s/^sha=.*/sha=$digest/" "$setup" > "$root/setup.sh"

bash "$root/setup.sh" probe
grep -qx 'ready=true' "$GITHUB_OUTPUT"
grep -qxF "VP3_VIDEO_FFMPEG=$root/bin/ffmpeg" "$GITHUB_ENV"
grep -qxF "VP3_VIDEO_FFPROBE=$root/bin/ffprobe" "$GITHUB_ENV"
[[ ! -e $RUNNER_TEMP/requests ]]
: > "$GITHUB_OUTPUT"
: > "$GITHUB_ENV"
TEST_RATE=25 bash "$root/setup.sh" probe
grep -qx 'ready=false' "$GITHUB_OUTPUT"
grep -qxF "cache_key=vp3-ffmpeg-linux-x64-$digest" "$GITHUB_OUTPUT"
[[ ! -s $GITHUB_ENV ]]

bash "$root/setup.sh" install
grep -q '^VP3_VIDEO_FFPROBE=.*/ffprobe$' "$GITHUB_ENV"
bash "$root/setup.sh" install
[[ $(wc -l < "$RUNNER_TEMP/requests") == 1 ]]
archive="$RUNNER_TEMP/vp3-ffmpeg/ffmpeg.tar.xz"
echo damaged > "$archive"
bash "$root/setup.sh" install
[[ $(wc -l < "$RUNNER_TEMP/requests") == 2 ]]
cmp "$archive" "$RUNNER_TEMP/source"

: > "$GITHUB_ENV"
if TEST_RATE=25 bash "$root/setup.sh" install; then exit 1; fi
[[ ! -s $GITHUB_ENV ]]
echo damaged > "$archive"
echo damaged > "$RUNNER_TEMP/source"
if bash "$root/setup.sh" install 2>"$root/error"; then exit 1; fi
grep -q 'checksum mismatch' "$root/error"
[[ ! -s $GITHUB_ENV ]]
echo 'PASS runner tools, codec rejection, download, cache hit, cache repair and checksum rejection'
