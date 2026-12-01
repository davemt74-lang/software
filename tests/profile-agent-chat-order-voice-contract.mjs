import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const read = rel => fs.readFileSync(path.join(root, rel), 'utf8');

const chatApi = read('api/chat-v236.php');
const attentionApi = read('api/chat-notifications-brain-v240.php');
const settings = read('includes/chat-settings-v237.php');
const settingsApi = read('api/chat-settings-v237.php');
const settingsJs = read('chat-settings-v237.js');
const attentionJs = read('chat-notifications-drawer-v240.js');
const memberMenu = read('includes/member-user-menu.php');
const memberNavigation = read('includes/member-navigation.php');
const memberHeader = read('includes/member-header.php');
const agentVoiceMenu = read('member-agent-voice-menu.js');
const voiceProfileApi = read('api/studio-voice-profile.php');
const profileAgent = read('profile-agent.php');
const transcriptionCanvas = read('chat-transcription-canvas.js');

assert.match(settings, /'agent_voice_enabled'\s*=>\s*true/, 'Agent Voice must have a persisted default');
assert.match(settings, /agent_voice_enabled/, 'Agent Voice must live in canonical Chat Settings storage');
assert.match(settingsApi, /save_agent_voice/, 'Agent Voice must support a focused settings mutation');
assert.match(memberMenu, /data-vp3-global-agent-voice/, 'shared member menu must render the focused Agent Voice control inside the Agent + Voice dashboard');
assert.match(memberMenu, /My ElevenLabs voice clone/, 'shared member menu must expose the existing user clone setting rather than a second voice system');
assert.match(agentVoiceMenu, /save_agent_voice/, 'compact Agent Voice control must persist through canonical Chat Settings');
assert.match(agentVoiceMenu, /voice_enabled/, 'per-Agent voice selection must reuse the existing account voice_enabled setting');
assert.match(agentVoiceMenu, /has_clone_binding/, 'clone selection must be backed by the real Voice Profile binding');
assert.match(agentVoiceMenu, /stonefellow:agent-voice/, 'compact Agent Voice changes must be broadcast to active Chat runtime');
assert.doesNotMatch(agentVoiceMenu, /ELEVENLABS_API_KEY|xi-api-key|ai_elevenlabs_api_key|ai_decrypt_secret/i, 'browser Agent Voice controls must never receive ElevenLabs credentials');
assert.match(voiceProfileApi, /studio_voice_profile_elevenlabs_key/, 'ElevenLabs provider credentials must remain server-side in the existing Voice Profile implementation');
assert.match(memberNavigation, /data-agent-voice-toggle/, 'canonical navigation helper may retain the legacy Agent Voice toggle markup for backward-compatible surfaces');
assert.match(memberNavigation, /has_permission\('chat\.access',\s*\$user\)/, 'Agent Voice controls must remain Chat-permission gated');
assert.match(settingsJs, /ensureAgentVoiceToggle/, 'legacy Main Feed profile menu remains backward compatible with the established Agent Voice setting');
assert.match(settingsJs, /stonefellow:agent-voice/, 'legacy Agent Voice changes are broadcast to active Chat runtime');
assert.match(attentionApi, /'agent_voice_enabled'=>member_agent_voice_enabled\(\$user\)/, 'Activity Center state must include persisted Agent Voice preference');
assert.match(attentionJs, /function agentVoiceEnabled\(/, 'attention speech must read Agent Voice preference');
assert.match(attentionJs, /if \(!agentVoiceEnabled\(\) \|\| generation !== speechGeneration\) return false;/, 'voice-off or cancelled attention stays visual without speaking');
assert.match(attentionJs, /await requestState\('state'(?:,[^\n]*)?\)[\s\S]*agent_voice_enabled[\s\S]*agentVoicePreference = state\.agent_voice_enabled !== false/, 'Activity Center must apply persisted Agent Voice before polling');
assert.match(attentionJs, /refresh\(false\)\.finally\(startAttentionPolling\)/, 'initial attention polling waits for the voice preference state request');
assert.match(attentionJs, /function chatCanvasAvailable\(/, 'Activity Center can run on member pages without pretending they are Chat canvases');
assert.match(attentionJs, /if \(!chatCanvasAvailable\(\)\) return/, 'non-Chat pages must not retry Chat presentation forever');

assert.match(attentionApi, /\$notification\['created_at'\]/, 'attention persistence uses notification event time');
assert.match(attentionApi, /context_json,created_at\) VALUES/, 'attention messages persist their event timestamp');
const historyPage=read('includes/agent-chat-history-page-v1.php');
assert.match(chatApi, /vp3_chat_history_window_v1\(/, 'conversation loading uses the shared bounded history window');
assert.match(historyPage, /ORDER BY id /, 'stable saved-message IDs own paging despite backdated notification timestamps');
assert.match(historyPage, /array_reverse\(\$rows\)/, 'each saved window remains oldest-to-newest in the canvas');

assert.match(profileAgent, /require __DIR__ \. '\/includes\/member-header\.php'/, 'Profile Agent uses the universal member header');
assert.doesNotMatch(profileAgent, /<header class="chat-topbar profile-agent-topbar">/, 'Profile Agent must not keep a second hand-built member topbar');
assert.match(memberHeader, /chat-notifications-drawer-v240\.js/, 'universal member header loads tabbed Activity Center');
assert.match(memberHeader, /vp3_member_transcriptions_runtime_v1\(\$memberHeaderUser\)/, 'universal member header loads the shared Transcription Activity runtime');
assert.match(read('includes/member-transcriptions-v1.php'), /chat-transcription-canvas\.js/, 'shared member runtime loads the native Transcription Activity script');
assert.match(memberHeader, /STONEFELLOW_NOTIFICATION_DRAWER/, 'universal header configures notification UI');
assert.match(memberHeader, /has_permission\('chat\.access',\s*\$memberHeaderUser\)/, 'Chat-only member-header runtimes remain capability gated');
assert.doesNotMatch(transcriptionCanvas, /if\(!thread\)return/, 'Transcription Activity must work outside Main Feed');
assert.match(transcriptionCanvas, /if\(thread\)\{/, 'Chat-specific transcription observation remains guarded');

console.log('profile-agent-chat-order-voice contract: PASS');

