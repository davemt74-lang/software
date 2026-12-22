<?php
declare(strict_types=1);

require_once __DIR__.'/agent-chat-boundary-v380.php';
require_once __DIR__.'/coding-canvas-artwork-v1.php';
require_once __DIR__.'/coding-canvas-library-image-v1.php';
require_once __DIR__.'/coding-canvas-provider-v1.php';
require_once __DIR__.'/shared-folders-v161.php';
require_once __DIR__.'/schema-metadata.php';
require_once __DIR__.'/coding-canvas-checks-contract-v1.php';
require_once __DIR__.'/coding-canvas-checks-schema-v1.php';
require_once __DIR__.'/coding-canvas-response-schema-v1.php';
require_once __DIR__.'/coding-canvas-images-schema-v1.php';

require_once __DIR__.'/coding-canvas-recovery-v1.php';

function vp3_coding_canvas_schema_v1(PDO $pdo): void
{
    $options = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvases_v1 (
        id CHAR(36) PRIMARY KEY,
        owner_user_id INT UNSIGNED NOT NULL,
        agent_id BIGINT UNSIGNED NOT NULL,
        conversation_id BIGINT UNSIGNED NOT NULL,
        folder_id BIGINT UNSIGNED NOT NULL UNIQUE,
        title VARCHAR(190) NOT NULL,
        state_item_id INT UNSIGNED NOT NULL UNIQUE,
        state_version BIGINT UNSIGNED NOT NULL DEFAULT 1,
        active_revision INT UNSIGNED NULL,
        draft_revision INT UNSIGNED NULL,
        chat_hidden TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (folder_id) REFERENCES artist_transcript_folders_v177(id) ON DELETE CASCADE
    )".$options);
    $pdo->exec("CREATE TABLE IF NOT EXISTS vp3_coding_canvas_versions_v1 (
        canvas_id CHAR(36) NOT NULL,
        revision INT UNSIGNED NOT NULL,
        run_id BIGINT UNSIGNED NULL,
        code_item_id INT UNSIGNED NOT NULL UNIQUE,
        artifact_hash CHAR(64) NOT NULL,
        tested_state_revision CHAR(64) NULL,
        ever_activated TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (canvas_id,revision),
        UNIQUE (canvas_id,run_id),
        FOREIGN KEY (canvas_id) REFERENCES vp3_coding_canvases_v1(id) ON DELETE CASCADE
    )".$options);
    if (!vp3_coding_canvas_visibility_ready_v1($pdo)) {
        try {
            $pdo->exec('ALTER TABLE vp3_coding_canvases_v1 ADD COLUMN chat_hidden TINYINT NOT NULL DEFAULT 0');
        } catch (PDOException $error) {
            if (!vp3_coding_canvas_visibility_ready_v1($pdo)) throw $error;
        }
    }
    require_once __DIR__.'/coding-canvas-source-v1.php';
    vp3_coding_canvas_source_schema_v1($pdo);
    vp3_coding_canvas_checks_schema_v1($pdo);
    vp3_canvas_recovery_schema_v1($pdo);
    vp3_coding_canvas_response_schema_v1($pdo);
    vp3_coding_canvas_images_schema_v1($pdo);
}

function vp3_coding_canvas_visibility_ready_v1(PDO $pdo): bool
{
    return schema_metadata_column_exists($pdo,'vp3_coding_canvases_v1','chat_hidden');
}

function vp3_coding_canvas_ready_v1(PDO $pdo): bool
{
    try {
        return $pdo->query('SELECT c.state_version, v.tested_state_revision
            FROM vp3_coding_canvases_v1 c JOIN vp3_coding_canvas_versions_v1 v ON v.canvas_id=c.id
            WHERE 1=0') !== false;
    } catch (PDOException) {
        return false;
    }
}

function vp3_coding_canvas_authority_v1(PDO $pdo, array $user, int $agentId, bool $manage = false): ?array
{
    if ((int)($user['id'] ?? 0) < 1 || (isset($user['is_active']) && empty($user['is_active']))
        || $agentId < 0 || vp3_participant_scope_v1() !== null || !has_permission('chat.access', $user)) {
        throw new RuntimeException('A signed-in Agent Chat account is required.', 403);
    }
    if (!personal_capability_has_v242('personal_knowledge.access', $user)
        || ($manage && !personal_capability_has_v242('personal_knowledge.manage', $user))) {
        throw new RuntimeException('This account cannot access the required private Knowledge storage.', 403);
    }
    if (!vp3_coding_canvas_ready_v1($pdo) || !personal_knowledge_available($user)
        || !shared_folders_v161_ready() || !column_exists('knowledge_items', 'folder_id')) {
        throw new RuntimeException('Coding Canvas storage is unavailable until the database upgrade is complete.', 503);
    }
    return vp3_agent_chat_resolve_agent_v380($pdo, $user, $agentId);
}

function vp3_coding_canvas_id_v1(string $id): string
{
    $id = strtolower($id);
    if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id)) {
        throw new InvalidArgumentException('Invalid Coding Canvas ID.', 422);
    }
    return $id;
}

/** Join a worker transaction when saving a run outcome and its draft together. */
function vp3_coding_canvas_atomic_v1(PDO $pdo, int $owner, callable $work): array
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        vp3_ai_service_usage_lock_owner_v1($pdo, $owner);
        $result = $work();
        if ($ownsTransaction) $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function vp3_coding_canvas_row_v1(PDO $pdo, int $owner, int $agentId, string $id, bool $lock = false): ?array
{
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $query = $pdo->prepare("SELECT c.*, s.content_text AS state_content FROM vp3_coding_canvases_v1 c
        JOIN artist_transcript_folders_v177 f ON f.id=c.folder_id AND f.created_by_user_id=c.owner_user_id
        LEFT JOIN knowledge_items s ON s.id=c.state_item_id AND s.created_by_user_id=c.owner_user_id
          AND s.folder_id=c.folder_id AND s.knowledge_scope='personal' AND s.visibility='private' AND s.is_published=0
        WHERE c.owner_user_id=? AND c.agent_id=? AND c.id=?".$suffix);
    $query->execute([$owner, $agentId, $id]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function vp3_coding_canvas_require_row_v1(PDO $pdo, int $owner, int $agentId, string $id, bool $lock = false): array
{
    $canvas = vp3_coding_canvas_row_v1($pdo, $owner, $agentId, $id, $lock);
    if (!$canvas) throw new RuntimeException('Coding Canvas not found for this Agent.', 404);
    return $canvas;
}

function vp3_coding_canvas_public_v1(array $row): array
{
    return [
        'id' => (string)$row['id'],
        'title' => (string)$row['title'],
        'agent_id' => (int)$row['agent_id'],
        'conversation_id' => (int)$row['conversation_id'],
        'folder_id' => (int)$row['folder_id'],
        'active_revision' => $row['active_revision'] === null ? null : (int)$row['active_revision'],
        'draft_revision' => $row['draft_revision'] === null ? null : (int)$row['draft_revision'],
        'hidden' => !empty($row['chat_hidden']),
        'updated_at' => (string)$row['updated_at'],
    ];
}

function vp3_coding_canvas_insert_item_v1(PDO $pdo, int $owner, int $folderId, string $title, string $fileName, string $json): int
{
    $insert = $pdo->prepare("INSERT INTO knowledge_items
        (title, description, file_name, file_type, mime_type, file_size, content_text,
         visibility, is_published, created_by_user_id, knowledge_scope, folder_id)
        VALUES (?, 'Saved by Coding Canvas in Agent Chat.', ?, 'coding_canvas', 'application/json', ?, ?, 'private', 0, ?, 'personal', ?)");
    $insert->execute([$title, $fileName, strlen($json), $json, $owner, $folderId]);
    return (int)$pdo->lastInsertId();
}

function vp3_coding_canvas_item_content_v1(PDO $pdo, array $row, int $itemId): string
{
    $query = $pdo->prepare("SELECT content_text FROM knowledge_items
        WHERE id=? AND created_by_user_id=? AND folder_id=? AND knowledge_scope='personal'
          AND visibility='private' AND is_published=0");
    $query->execute([$itemId, (int)$row['owner_user_id'], (int)$row['folder_id']]);
    $content = $query->fetchColumn();
    if (!is_string($content)) throw new RuntimeException('A private Coding Canvas document is unavailable.', 409);
    return $content;
}

function vp3_coding_canvas_state_json_v1(array|stdClass $state): string
{
    if (is_array($state) && $state !== [] && array_is_list($state)) {
        throw new InvalidArgumentException('App data must be a JSON object.', 422);
    }
    try {
        $json = json_encode((object)$state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 24);
    } catch (JsonException $e) {
        throw new InvalidArgumentException('App data must be a valid JSON object with at most 24 levels.', 422, $e);
    }
    if (strlen($json) > 65536) throw new InvalidArgumentException('App data is limited to 64 KiB.', 422);
    return $json;
}

function vp3_coding_canvas_state_v1(PDO $pdo, array $row): array
{
    $json = $row['state_content'];
    if (!is_string($json)) throw new RuntimeException('The private Coding Canvas app data is unavailable.', 409);
    $value = json_decode($json, false, 25);
    if (!$value instanceof stdClass) throw new RuntimeException('The saved Coding Canvas app data is invalid.', 409);
    return [
        'revision' => hash('sha256', $row['id'].'|'.$row['state_version'].'|'.$row['active_revision'].'|'.$json),
        'value' => $value,
    ];
}

function vp3_coding_canvas_revisions_v1(PDO $pdo, string $id): array
{
    $query = $pdo->prepare('SELECT * FROM vp3_coding_canvas_versions_v1 WHERE canvas_id=? ORDER BY revision DESC');
    $query->execute([$id]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function vp3_coding_canvas_revision_public_v1(array $row, array $canvas, string $stateRevision): array
{
    $id = (int)$row['revision'];
    $status = match ($id) {
        $canvas['active_revision'] => 'active',
        $canvas['draft_revision'] => 'draft',
        default => 'saved',
    };
    $everApplied = (bool)$row['ever_activated'];
    return [
        'id' => $id,
        'source_hash' => (string)$row['artifact_hash'],
        'status' => $status,
        'test_passed' => $status === 'active' || $row['tested_state_revision'] === $stateRevision,
        'can_rollback' => $everApplied && $status !== 'active',
        'created_at' => (string)$row['created_at'],
    ];
}

function vp3_coding_canvas_artifact_projection_v1(PDO $pdo, array $canvas, array $version): array
{
    $json = vp3_coding_canvas_item_content_v1($pdo, $canvas, (int)$version['code_item_id']);
    if (!hash_equals((string)$version['artifact_hash'], hash('sha256', $json))) {
        throw new RuntimeException('The saved Coding Canvas code has changed outside Agent Chat.', 409);
    }
    $artifact = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    $commands = vp3_coding_canvas_command_list_v1($artifact['commands'] ?? []);
    $checks = vp3_coding_canvas_checks_v1($artifact['workflow_checks'] ?? [],true);
    $change=$artifact['change_check']??null;
    unset($artifact['change_check']);
    unset($artifact['commands'],$artifact['workflow_checks']);
    return ['artifact' => vp3_coding_canvas_artifact_v1($artifact), 'commands' => $commands, 'workflow_checks'=>$checks]+($change?['change_check'=>$change]:[]);
}

/** Load only the exact artifact for an already authorized Canvas row. */
function vp3_coding_canvas_revision_artifact_v1(PDO $pdo, array $canvas, int $revision): array
{
    $query = $pdo->prepare('SELECT code_item_id, artifact_hash FROM vp3_coding_canvas_versions_v1 WHERE canvas_id=? AND revision=?');
    $query->execute([$canvas['id'], $revision]);
    $version = $query->fetch(PDO::FETCH_ASSOC);
    if (!$version) throw new RuntimeException('Coding Canvas revision not found.', 404);
    return vp3_coding_canvas_artifact_projection_v1($pdo, $canvas, $version);
}

function vp3_coding_canvas_details_v1(PDO $pdo, array $row, ?int $version = null): array
{
    $canvas = vp3_coding_canvas_public_v1($row);
    $state = vp3_coding_canvas_state_v1($pdo, $row);
    $version ??= $canvas['active_revision'] ?? $canvas['draft_revision'];
    $versions = [];
    $selected = null;
    foreach (vp3_coding_canvas_revisions_v1($pdo, $canvas['id']) as $candidate) {
        $info = vp3_coding_canvas_revision_public_v1($candidate, $canvas, $state['revision']);
        $versions[] = $info;
        if ($info['id'] !== $version) continue;
        $selected = $info + vp3_coding_canvas_artifact_projection_v1($pdo, $row, $candidate);
        $point=vp3_canvas_recovery_point_v1($pdo,$canvas['id'],$version);
        $selected['requires_checks']=!empty($point['require_checks']);
        if($selected['can_rollback']){
            require_once __DIR__.'/coding-canvas-command-grants-v1.php';
            $prior=isset($point['state_json'])?json_decode($point['state_json'],false,25):null;
            $selected['compatible']=$prior instanceof stdClass && vp3_canvas_shape_matches_v1($prior,$state['value']);
            $selected['can_recover_copy']=$prior instanceof stdClass && !array_diff($selected['commands'],['app-data'])
                && !empty(vp3_coding_canvas_command_settings_v1($pdo,$row)['app_data']['app_access']);
        }
        $selected['workflow_result']=vp3_coding_canvas_check_report_v1($candidate['workflow_result_json']??null);
        if(!empty($selected['change_check']))$selected['needs_change_check']=vp3_canvas_change_missing_v5($selected);
    }
    if ($selected === null) throw new RuntimeException('Coding Canvas revision not found.', 404);
    $canvas += vp3_coding_canvas_artwork_urls_v1($pdo, (int)$row['owner_user_id'], $canvas['agent_id'], $canvas['id'], $version);
    return ['canvas' => $canvas, 'revision' => $selected, 'state' => $state, 'revisions' => $versions];
}

function vp3_coding_canvas_read_v1(PDO $pdo, array $user, int $agentId, string $canvasId, ?int $version = null): array
{
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId);
    $row = vp3_coding_canvas_require_row_v1($pdo, (int)$user['id'], $agentId, vp3_coding_canvas_id_v1($canvasId));
    return vp3_coding_canvas_details_v1($pdo, $row, $version);
}

// The private browser library belongs to the signed-in owner. A specific
// agent is still required by delegated clients such as the connected phone.
function vp3_coding_canvas_list_v1(PDO $pdo, array $user, ?int $agentId = null): array
{
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId ?? 0);
    $args = [(int)$user['id']];
    $scope = '';
    if ($agentId !== null) {
        $scope = ' AND c.agent_id=?';
        $args[] = $agentId;
    } elseif (schema_metadata_table_exists($pdo,'user_agents')) {
        $scope = ' AND (c.agent_id=0 OR EXISTS (SELECT 1 FROM user_agents a
            WHERE a.id=c.agent_id AND a.owner_user_id=c.owner_user_id AND a.is_active=1';
        $hasRole = schema_metadata_column_exists($pdo,'user_agents','agent_role');
        if ($hasRole) {
            $scope .= " AND a.agent_role NOT IN ('profile','platform_admin')";
        }
        if (schema_metadata_column_exists($pdo,'user_agents','is_profile_agent')) {
            // Profile settings can also assign the owner's personal default to
            // answer visitors. This owner-only list still includes its private apps.
            $scope .= $hasRole && schema_metadata_column_exists($pdo,'user_agents','is_default')
                ? " AND (a.is_profile_agent=0 OR (a.agent_role='personal' AND a.is_default=1))"
                : ' AND a.is_profile_agent=0';
        }
        $scope .= '))';
    } else {
        $scope = ' AND c.agent_id=0';
    }
    $query = $pdo->prepare('SELECT c.*,h.id AS saved_chat_id FROM vp3_coding_canvases_v1 c
        JOIN artist_transcript_folders_v177 f ON f.id=c.folder_id AND f.created_by_user_id=c.owner_user_id
        LEFT JOIN chat_conversations h ON h.id=c.conversation_id AND h.user_id=c.owner_user_id
        WHERE c.owner_user_id=?'.$scope.' ORDER BY c.updated_at DESC,c.id ASC');
    $query->execute($args);
    $canvases = $query->fetchAll(PDO::FETCH_ASSOC);
    if (!$canvases) return [];
    $artwork = vp3_coding_canvas_artwork_projection_v1($pdo, (int)$user['id'], $agentId);
    return array_map(static function (array $row) use ($artwork): array {
        // Deleting an old chat must not make the owner's saved app inaccessible.
        $row['conversation_id'] = (int)($row['saved_chat_id'] ?? 0);
        return vp3_coding_canvas_public_v1($row) + ($artwork[$row['id']] ?? []);
    }, $canvases);
}

function vp3_coding_canvas_create_folder_v1(PDO $pdo, array $user, string $id, string $title): int
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $suffix = $attempt === 0 ? '' : ' ('.substr($id, 0, 8).($attempt === 1 ? '' : '-'.$attempt).')';
        $name = rtrim(mb_substr($title, 0, 80 - strlen($suffix), 'UTF-8')).$suffix;
        try {
            return (int)shared_folders_v161_create($pdo, $user, $name)['id'];
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'A folder with that name already exists.') throw $e;
        }
    }
    throw new RuntimeException('A unique Knowledge folder name could not be allocated.', 409);
}

function vp3_coding_canvas_save_draft_v1(
    PDO $pdo, array $user, int $agentId, int $cid, string $canvasId, string $title, array $code, array $initialState,
    int $runId = 0, ?int $expectedDraft = null, ?int $expectedActive = null, array $commands = [], array $workflowChecks = [], bool $requireChecks = false, ?array $changeCheck = null
): array {
    $agent = vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
    $id = vp3_coding_canvas_id_v1($canvasId);
    $owner = (int)$user['id'];
    $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
    $title = mb_substr($title !== '' ? $title : 'Coding Canvas', 0, 190, 'UTF-8');
    $source=vp3_coding_canvas_artifact_v1($code);
    $commands=vp3_coding_canvas_command_list_v1($commands);
    if($commands)$source['commands']=$commands;
    $workflowChecks=vp3_coding_canvas_checks_v1($workflowChecks,$changeCheck!==null);
    if($changeCheck!==null){
        $source['change_check']=$changeCheck;
        $requireChecks=true;
    }
    if($workflowChecks)$source['workflow_checks']=$workflowChecks;
    $json=json_encode($source,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);

    return vp3_coding_canvas_atomic_v1($pdo, $owner, static function () use (
        $pdo, $user, $agent, $owner, $agentId, $cid, $id, $title, $json, $initialState, $runId, $expectedDraft, $expectedActive, $requireChecks
    ): array {
        $row = vp3_coding_canvas_row_v1($pdo, $owner, $agentId, $id, true);
        if (!$row) {
            if ($expectedDraft !== null || $expectedActive !== null) {
                throw new RuntimeException('Coding Canvas not found for this Agent.', 404);
            }
            $claimed = $pdo->prepare('SELECT 1 FROM vp3_coding_canvases_v1 WHERE id=?');
            $claimed->execute([$id]);
            if ($claimed->fetchColumn()) throw new RuntimeException('Coding Canvas not found for this Agent.', 404);
            $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if (!vp3_agent_chat_conversation_v380($pdo, $cid, $owner, $agent, $mysql)) {
                throw new RuntimeException('Conversation not found for this Agent.', 404);
            }
            $state = vp3_coding_canvas_state_json_v1($initialState);
            $folder = vp3_coding_canvas_create_folder_v1($pdo, $user, $id, $title);
            $stateItem = vp3_coding_canvas_insert_item_v1($pdo, $owner, $folder, 'App data', 'app-data.json', $state);
            $pdo->prepare('INSERT INTO vp3_coding_canvases_v1
                (id, owner_user_id, agent_id, conversation_id, folder_id, title, state_item_id)
                VALUES (?,?,?,?,?,?,?)')->execute([$id, $owner, $agentId, $cid, $folder, $title, $stateItem]);
            $version = 1;
        } else {
            if ((int)$row['conversation_id'] !== $cid) throw new RuntimeException('The Coding Canvas origin changed.', 409);
            if ($runId > 0) {
                $previous = $pdo->prepare('SELECT revision FROM vp3_coding_canvas_versions_v1 WHERE canvas_id=? AND run_id=?');
                $previous->execute([$id, $runId]);
                $alreadySaved = $previous->fetchColumn();
                if ($alreadySaved !== false) return vp3_coding_canvas_details_v1($pdo, $row, (int)$alreadySaved);
            }
            $canvas = vp3_coding_canvas_public_v1($row);
            if ($canvas['draft_revision'] !== $expectedDraft || $canvas['active_revision'] !== $expectedActive) {
                throw new RuntimeException('The Coding Canvas changed. Reload it before saving a new revision.', 409);
            }
            $latest = $pdo->prepare('SELECT MAX(revision) FROM vp3_coding_canvas_versions_v1 WHERE canvas_id=?');
            $latest->execute([$id]);
            $version = (int)$latest->fetchColumn() + 1;
            $folder = $canvas['folder_id'];
        }
        $codeItem = vp3_coding_canvas_insert_item_v1(
            $pdo, $owner, $folder, 'Code revision '.$version, 'code-r'.$version.'.json', $json
        );
        $pdo->prepare('INSERT INTO vp3_coding_canvas_versions_v1
            (canvas_id, revision, run_id, code_item_id, artifact_hash) VALUES (?,?,?,?,?)')
            ->execute([$id, $version, $runId > 0 ? $runId : null, $codeItem, hash('sha256', $json)]);
        if($requireChecks)vp3_canvas_checkpoint_v1($pdo,$id,$version,null,true);
        $pdo->prepare('UPDATE vp3_coding_canvases_v1 SET draft_revision=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
            ->execute([$version, $id]);
        return vp3_coding_canvas_details_v1(
            $pdo, vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id), $version
        );
    });
}

function vp3_coding_canvas_mark_tested_v1(
    PDO $pdo, array $user, int $agentId, string $canvasId, int $revision, string $stateRevision, ?string $expectedImage=null
): array {
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
    $id = vp3_coding_canvas_id_v1($canvasId);
    $owner = (int)$user['id'];
    return vp3_coding_canvas_atomic_v1($pdo, $owner, static function () use ($pdo, $owner, $agentId, $id, $revision, $stateRevision, $expectedImage): array {
        $row = vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id, true);
        $details = vp3_coding_canvas_details_v1($pdo, $row, $revision);
        if ((!$details['revision']['can_rollback'] && $details['canvas']['draft_revision'] !== $revision) || !hash_equals($details['state']['revision'], $stateRevision)) {
            throw new RuntimeException('The draft or saved app data changed. Reload it before testing again.', 409);
        }
        vp3_coding_canvas_library_image_assert_version_v1($pdo,$row,$revision,$expectedImage);
        if($details['revision']['can_rollback'])vp3_canvas_validate_preview_v1($details['revision']+['startup_only'=>true]);
        if(!vp3_canvas_change_proof_v5($details['revision']))throw new RuntimeException('Verify the requested change on this exact draft first.',409);
        if($details['revision']['workflow_checks']){
            $report=$details['revision']['workflow_result'];
            if(($report['status']??null)!=='passed'||!hash_equals($stateRevision,(string)($report['state_revision']??''))
                ||!hash_equals($details['revision']['source_hash'],(string)($report['source_hash']??''))
                ||!hash_equals(vp3_coding_canvas_checks_hash_v1($details['revision']['workflow_checks']),(string)($report['checks_hash']??'')))
                throw new RuntimeException('Pass the saved workflow checks before using this draft.',409);
        }
        $pdo->prepare('UPDATE vp3_coding_canvas_versions_v1 SET tested_state_revision=? WHERE canvas_id=? AND revision=?')
            ->execute([$stateRevision, $id, $revision]);
        return vp3_coding_canvas_details_v1($pdo, $row, $revision);
    });
}

function vp3_coding_canvas_activate_v1(
    PDO $pdo, array $user, int $agentId, string $canvasId, int $version, ?int $expectedActive, ?string $expectedImage=null
): array {
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
    $id = vp3_coding_canvas_id_v1($canvasId);
    $owner = (int)$user['id'];
    return vp3_coding_canvas_atomic_v1($pdo, $owner, static function () use ($pdo, $user, $owner, $agentId, $id, $version, $expectedActive, $expectedImage): array {
        $row = vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id, true);
        $details = vp3_coding_canvas_details_v1($pdo, $row, $version);
        $canvas = $details['canvas'];
        if ($canvas['active_revision'] !== $expectedActive) {
            throw new RuntimeException('The active Coding Canvas revision changed. Reload it first.', 409);
        }
        vp3_coding_canvas_library_image_assert_version_v1($pdo,$row,$version,$expectedImage);
        if ($canvas['active_revision'] === $version) return $details;
        $isDraft = $canvas['draft_revision'] === $version;
        $revision = $details['revision'];
        if($revision['requires_checks']&&!$revision['workflow_checks']){
            $revision['sample_verified']=vp3_canvas_email_outcome_v1($pdo,$user,$agentId,$details);
        }
        if(!vp3_canvas_change_proof_v5($revision))throw new RuntimeException('Verify the requested change before activation.',409);
        vp3_canvas_validate_preview_v1($revision);
        if ((!$revision['can_rollback'] && !$isDraft) || !$revision['test_passed']) {
            throw new RuntimeException('Test the current draft against the current app data before applying it.', 409);
        }
        if($expectedActive!==null)vp3_canvas_checkpoint_v1($pdo,$id,$expectedActive,$row['state_content'],false);
        $pdo->prepare('UPDATE vp3_coding_canvas_versions_v1 SET ever_activated=1 WHERE canvas_id=? AND revision=?')
            ->execute([$id, $version]);
        $pdo->prepare('UPDATE vp3_coding_canvases_v1
            SET active_revision=?,draft_revision=?,state_version=state_version+1,updated_at=CURRENT_TIMESTAMP WHERE id=?')
            ->execute([$version, $isDraft ? null : $canvas['draft_revision'], $id]);
        return vp3_coding_canvas_details_v1(
            $pdo, vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id), $version
        );
    });
}

function vp3_coding_canvas_save_state_v1(
    PDO $pdo, array $user, int $agentId, string $canvasId, int $activeVersion, string $expectedStateRevision, array|stdClass $state
): array {
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
    $id = vp3_coding_canvas_id_v1($canvasId);
    $owner = (int)$user['id'];
    $json = vp3_coding_canvas_state_json_v1($state);
    return vp3_coding_canvas_atomic_v1($pdo, $owner, static function () use ($pdo, $owner, $agentId, $id, $activeVersion, $expectedStateRevision, $json): array {
        $row = vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id, true);
        if ($row['active_revision'] === null || (int)$row['active_revision'] !== $activeVersion
            || !hash_equals(vp3_coding_canvas_state_v1($pdo, $row)['revision'], $expectedStateRevision)) {
            throw new RuntimeException('The saved Coding Canvas app or data changed. Reload it first.', 409);
        }
        require_once __DIR__.'/coding-canvas-command-grants-v1.php';
        $grants=vp3_coding_canvas_command_settings_v1($pdo,$row);
        if(empty($grants['app_data']['app_access'])){
            throw new RuntimeException('App data access is turned off for this Canvas.',403);
        }
        if(!empty($grants['gmail']['app_access'])
            &&in_array('gmail',vp3_coding_canvas_revision_artifact_v1($pdo,$row,$activeVersion)['commands'],true)){
            throw new RuntimeException('This Canvas uses read-only data while Gmail access is on.',403);
        }
        if($row['state_content']===$json){
            return vp3_coding_canvas_details_v1($pdo,$row);
        }
        $pdo->prepare("UPDATE knowledge_items SET content_text=?,file_size=?,updated_at=CURRENT_TIMESTAMP
            WHERE id=? AND created_by_user_id=? AND folder_id=? AND knowledge_scope='personal' AND visibility='private' AND is_published=0")
            ->execute([$json, strlen($json), (int)$row['state_item_id'], $owner, (int)$row['folder_id']]);
        $pdo->prepare('UPDATE vp3_coding_canvases_v1 SET state_version=state_version+1,updated_at=CURRENT_TIMESTAMP WHERE id=?')
            ->execute([$id]);
        if(!empty($grants['app_data']['specialist_review'])){
            require_once __DIR__.'/agent-coordination-source-change-v1.php';
            vp3_coordination_source_changed_v1($pdo,$owner,$agentId);
        }
        return vp3_coding_canvas_details_v1($pdo, vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id));
    });
}

function vp3_coding_canvas_delete_v1(PDO $pdo, array $user, int $agentId, string $canvasId, bool $deleteFolder): array
{
    vp3_coding_canvas_authority_v1($pdo, $user, $agentId, true);
    $id = vp3_coding_canvas_id_v1($canvasId);
    $owner = (int)$user['id'];
    return vp3_coding_canvas_atomic_v1($pdo, $owner, static function () use ($pdo, $user, $owner, $agentId, $id, $deleteFolder): array {
        $row = vp3_coding_canvas_require_row_v1($pdo, $owner, $agentId, $id, true);
        $folderId = (int)$row['folder_id'];
        if ($deleteFolder) {
            $delete = $pdo->prepare("DELETE FROM knowledge_items WHERE id=? AND created_by_user_id=? AND folder_id=?
                AND knowledge_scope='personal' AND visibility='private' AND is_published=0");
            foreach (vp3_coding_canvas_revisions_v1($pdo, $id) as $version) {
                $delete->execute([(int)$version['code_item_id'], $owner, $folderId]);
            }
            $delete->execute([(int)$row['state_item_id'], $owner, $folderId]);
            $pdo->prepare("DELETE FROM knowledge_items WHERE created_by_user_id=? AND folder_id=? AND file_type='coding_canvas'
                AND knowledge_scope='personal' AND visibility='private' AND is_published=0 AND (file_name=? OR file_name LIKE ? OR file_name LIKE ?)")
                ->execute([$owner, $folderId, VP3_CODING_CANVAS_ICON_FILE_V1, VP3_CODING_CANVAS_THUMBNAIL_PREFIX_V1.'%',
                    VP3_CODING_CANVAS_LIBRARY_IMAGE_PREFIX_V1.'%']);
        }
        if(schema_metadata_table_exists($pdo,'vp3_canvas_recovery_v1'))
            $pdo->prepare('DELETE FROM vp3_canvas_recovery_v1 WHERE canvas_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM vp3_coding_canvases_v1 WHERE id=?')->execute([$id]);
        if ($deleteFolder) shared_folders_v161_delete($pdo, $user, $folderId);
        return ['id' => $id, 'folder_id' => $folderId, 'deleted' => true, 'folder_deleted' => $deleteFolder];
    });
}

function vp3_coding_canvas_set_hidden_v1(PDO $pdo,array $user,int $agentId,string $canvasId,bool $hidden): array
{
    vp3_coding_canvas_authority_v1($pdo,$user,$agentId,true);
    if(!vp3_coding_canvas_visibility_ready_v1($pdo))throw new RuntimeException('Run Database Upgrade to hide Canvas apps.',503);
    $owner=(int)$user['id'];$id=vp3_coding_canvas_id_v1($canvasId);
    return vp3_coding_canvas_atomic_v1($pdo,$owner,static function()use($pdo,$owner,$agentId,$id,$hidden):array{
        $canvas=vp3_coding_canvas_require_row_v1($pdo,$owner,$agentId,$id,true);
        if(!empty($canvas['chat_hidden'])!==$hidden){
            $pdo->prepare('UPDATE vp3_coding_canvases_v1 SET chat_hidden=? WHERE id=? AND owner_user_id=? AND agent_id=?')
                ->execute([(int)$hidden,$id,$owner,$agentId]);
        }
        return ['id'=>$id,'hidden'=>$hidden];
    });
}

/** Keep regular Knowledge edits from breaking saved app revisions or app data. */
function vp3_coding_canvas_assert_knowledge_editable_v1(PDO $pdo, int $owner, array $itemIds): void
{
    if (!$itemIds || !vp3_coding_canvas_ready_v1($pdo)) return;
    $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
    $query = $pdo->prepare("SELECT 1 FROM vp3_coding_canvases_v1 c
        WHERE c.owner_user_id=? AND (c.state_item_id IN ($placeholders) OR EXISTS (
            SELECT 1 FROM vp3_coding_canvas_versions_v1 v WHERE v.canvas_id=c.id AND v.code_item_id IN ($placeholders)
        ) OR EXISTS (
            SELECT 1 FROM knowledge_items k WHERE k.folder_id=c.folder_id AND k.created_by_user_id=c.owner_user_id
              AND k.id IN ($placeholders) AND k.file_type='coding_canvas'
              AND (k.file_name=? OR k.file_name LIKE ? OR k.file_name LIKE ?)
        )) LIMIT 1");
    $query->execute([$owner, ...$itemIds, ...$itemIds, ...$itemIds, VP3_CODING_CANVAS_ICON_FILE_V1, VP3_CODING_CANVAS_THUMBNAIL_PREFIX_V1.'%',
        VP3_CODING_CANVAS_LIBRARY_IMAGE_PREFIX_V1.'%']);
    if ($query->fetchColumn()) throw new RuntimeException('Manage saved Canvas code, artwork, and app data from Agent Chat.', 409);
}
