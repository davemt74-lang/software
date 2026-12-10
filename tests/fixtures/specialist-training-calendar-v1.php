<?php
// Only the loopback browser fixture loads this disposable SQLite calendar.
require_once dirname(__DIR__,2).'/includes/specialist-training-calendar-v1.php';
require_once dirname(__DIR__,2).'/includes/notifications.php';
function agent_scheduling_schema_ready_v430(?PDO $pdo=null): bool {return false;}
function column_exists(string $table,string $column): bool {
    return in_array($column,array_column(db()->query('PRAGMA table_info('.$table.')')->fetchAll(),'name'),true);
}
db()->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));
if (!table_exists('user_calendar_events')) {
    db()->exec("CREATE TABLE user_calendar_events(id INTEGER PRIMARY KEY,owner_user_id INTEGER,created_by_user_id INTEGER,created_by_agent_id INTEGER,
        title TEXT,description TEXT,location TEXT,start_at_utc TEXT,end_at_utc TEXT,timezone TEXT,all_day INTEGER,source TEXT,source_reference TEXT,
        status TEXT,cancelled_at TEXT,recurrence TEXT DEFAULT 'none',agent_notifications INTEGER DEFAULT 0)");
    db()->exec('CREATE TABLE notifications(id INTEGER PRIMARY KEY,user_id INTEGER,type TEXT,title TEXT,body TEXT,target_url TEXT,source_type TEXT,source_id INTEGER)');
    vp3_training_calendar_install_v1(db());
    vp3_training_calendar_install_v1(db());
}
