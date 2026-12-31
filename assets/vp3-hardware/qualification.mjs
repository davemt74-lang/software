// Public qualification rules only. No browser report grants playback or resale rights.
export const profiles = {
    desktop: ['HomeServer · local output', 'Personal profile', 'Approved reader and pinned trust history. Local unlock only. Keep recovery and keys separate from sync.'],
    personal: ['Personal player', 'Personal profile', 'Requires protected storage, verified firmware and an independent reset path. A purchase has no renewal clock.'],
    speaker: ['Connected speaker', 'Selected output', 'Receive audio from one authorized host. No album, keys or library. Stop when deselected.'],
    online: ['Online player', 'Live check', 'Temporary playback authorization and bounded storage. No offline purchase rights.'],
    remote: ['Remote control', 'Session controls', 'Transport only. No audio, labels, account details or private queue. Revoke control when the source changes.'],
    starter: ['Audio Starter kit', 'Bench only', 'About five seconds of mono capture in RAM. USB audio transport and full album output are unverified.'],
    usb: ['USB or QR card', 'Delivery only', 'A passive copy needs readback and its matching insert. It consumes no player slot. QR inserts require individual print and scan checks.']
}
const prompts = {
    isolation: 'Switch accounts and verify no titles, history, artwork, wallet links or keys reach another user.',
    temporary: 'Disconnect and replay stale venue or controller commands. Reject them without interrupting local ownership.',
    upgrade: 'Reject an unsupported update. Interrupt an install, then verify safe rollback without restoring an old owner.',
    labels: 'Hide recording labels wherever the screen cannot explain their scope.',
    sound: 'Confirm physical sound and stable buffering. Remove the private route and check for silence on other speakers.',
    all: 'Play a full album with ordered repeats, seeks and matching cues. Measure first sound and drift externally.',
    session: 'Check per-installation identity, bounded storage and key expiry after the live session ends.',
    video: 'Check the signed video, captions and any AAC audio locally. Confirm missing codecs block unsupported playback.',
    local: 'Start offline without USB, clock, pairing, diagnostics or workers. Keep playing after the one-hour management session expires.',
    drive: 'Interrupt a copy on disposable media. Remove the source. Reboot after power loss and verify the last complete local copy.',
    recovery: 'Remove each disposable drive in turn. Compare every confirmed record and measure time to regain access on the surviving drive before resuming writes.',
    reset: 'Interrupt a reset, quarantine the device, then independently check erasure after reboot, firmware rollback and a second owner.',
    transfer: 'Use a new installation credential on another player to recover the same unit, File IDs and original order offline.',
    combined: 'Run recognition, camera, DDD, voice and recovery with playback on this same PC for at least 15 minutes. Check frame release and defer heavy work.'
}
export function checks(role,edition) {
    if (!Object.hasOwn(profiles,role) || ['starter','usb'].includes(role)) return []
    const keys = ['isolation','temporary','upgrade','labels']
    if (role !== 'remote') keys.push('sound','all')
    if (role === 'online') keys.push('session')
    if (['desktop','personal','online'].includes(role) && edition==='1.1') keys.push('video')
    if (role === 'desktop' || role === 'personal') keys.push('local','drive','reset','transfer')
    if (role === 'desktop') keys.push('combined','recovery')
    return keys.map(k=>[k,prompts[k]])
}
export const instruments = {
    elapsed: ['Full run · minutes', 0.01, 10080],
    temperature: ['Peak board temp · °C', -80, 250],
    memory: ['Peak RAM · MiB', 0.001, 1048576],
    budget: ['Power budget · W', 0.001, 100000],
    power: ['Peak draw · W', 0.001, 100000],
    startup: ['First sound · ms', 0.01, 3600000],
    drift: ['Worst absolute drift · ms', 0, 3600000],
    gaps: ['Audible gaps · count', 0, 1000000],
    seeks: ['Successful seeks · count', 1, 1000000],
    resets: ['Unplanned tracking resets', 0, 1000000],
    frames: ['Frames still held at stop', 0, 10000000],
    survivor: ['Worst drive recovery · s', 0, 86400],
    storage: ['Local capacity · GiB', 0.001, 1048576]
}
export function fields(role) {
    if (!checks(role).length) return []
    const keys = ['elapsed','temperature','memory','budget','power']
    if (role !== 'remote') keys.push('startup','drift','gaps','seeks')
    if (role === 'desktop') keys.push('resets','frames','survivor')
    if (['desktop','personal','online'].includes(role)) keys.push('storage')
    return keys
}
export const boards = {
    windows:'Windows PC', lyrat:'ESP32-LyraT-Mini V1.2', s31:'ESP32-S31-Korvo-1 V1.1', other:'Unlisted board'
}
export const decoders = {native:'Native MP3', bundled:'Bundled MP3', pcm:'PCM from host', none:'No decoder'}
export const outputs = {local:'Private wired', wireless:'Selected wireless', builtin:'Built-in speaker', none:'No audio'}
export const counts = ['gaps','resets','seeks','frames']
const known = (items,value) => typeof value === 'string' && Object.hasOwn(items,value) ? value : null
const version = value => typeof value === 'string' && /^\d{1,6}(?:\.\d{1,6}){1,3}$/.test(value) ? value : null

// Build an allowlisted summary. Dropping unrecognised properties is essential because
// the original evidence may contain device identifiers or private listener information.
export function review(input) {
    const role = known(profiles,input.role)
    const product = ['VP3','Stoneward'].includes(input.product) ? input.product : null
    const board = known(boards,input.board), decoder=known(decoders,input.decoder), output=known(outputs,input.output)
    const player=['desktop','personal','online'].includes(role)
    const firmware=version(input.firmware), reader=player?version(input.reader):null
    const edition=player && ['1.0','1.1'].includes(input.edition)?input.edition:null
    const scope = ['physical','simulation'].includes(input.scope) ? input.scope : null
    const observed = {}, measurements = {}, blockers = []
    const eligible = checks(role,edition)
    const missing = []
    if (!product || !scope || !board || !firmware || !decoder || !output) missing.push('Configuration')
    if (!eligible.length) blockers.push('No powered player evidence accepted for this class.')
    if (scope !== 'physical') blockers.push('Physical measurements required.')
    if (board==='other') blockers.push('Independent board identification required.')
    if (board==='lyrat' || board==='s31') blockers.push('This starter board has no verified album playback path.')
    if (role==='desktop' && board!=='windows') blockers.push('Select the reference Windows PC for HomeServer.')
    if (role==='remote') {
        if (decoder!=='none' || output!=='none') blockers.push('Control only. Audio belongs on the selected host.')
    } else {
        if (output==='none' || decoder==='none') blockers.push('No audio path selected.')
        if (role!=='speaker' && decoder==='pcm') blockers.push('A player needs its own decoder.')
        if (player && !edition) blockers.push('Unknown edition version.')
        if (player && !reader) missing.push('Reader version')
        if (reader && !['1.0','1.1'].includes(reader)) blockers.push('Unrecognized reader profile.')
        if (reader==='1.0' && edition==='1.1') blockers.push('Video editions require VP3M 1.1.')
    }
    for (const key of fields(role)) {
        const value = input[key]
        const [label,low,high] = instruments[key]
        if (!Number.isFinite(value) || value<low || value>high ||
            (counts.includes(key) && !Number.isInteger(value))) missing.push(label)
        else measurements[key]=value
    }
    if (role!=='remote' && measurements.elapsed<15) blockers.push('Run shorter than 15 minutes.')
    if (measurements.frames) blockers.push('Frames still held after capture stopped.')
    if (measurements.power>measurements.budget) blockers.push('Power budget exceeded.')
    if (measurements.gaps || measurements.resets) blockers.push('Investigate interruptions and repeat on the same configuration.')
    for (const [key,label] of eligible) {
        observed[key]=input[key]===true
        if (!observed[key]) missing.push(label)
    }
    return {
        schema:'vp3.hardware.observation.v1', product, role, board, firmware, reader, edition, decoder, output, scope,
        measurements, observed, missing, blockers,
        disposition:blockers.length?'hold':missing.length?'incomplete':'independent-review',
        certified:false, eraseVerified:false, resaleAllowed:false
    }
}

export function returnRoute(condition) {
    switch (condition) {
        case 'sealed': return 'Hold for inspection. Check the seal, insert, unit and stock history against the original run. Do not automatically restock.'
        case 'opened': return 'Quarantine this copy. Treat a visible insert or exposed invitation as used. Keep it out of new inventory.'
        case 'failed': return 'Quarantine the card. Preserve the original order, unit and File IDs. Check the existing personal backup first. Use assisted recovery for the same purchase when available. Never issue a second sale or overwrite the original.'
        default: return 'Quarantine until the card and insert can be accounted for. A refund cannot erase an offline copy.'
    }
}
