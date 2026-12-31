import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// These fixtures exercise an installation without optional site credentials.
// Read the runtime catalog, since the definitions also include optional roles.
export function dddSpecialistLabels() {
  const php = process.env.VP3_PHP_BINARY || 'php';
  const code = "require 'includes/agent-specialist-catalog-v1.php';" +
    "echo json_encode(array_column(vp3_specialist_catalog_v1(), 'label', 'id'), JSON_THROW_ON_ERROR);";
  return JSON.parse(execFileSync(php, ['-r', code], {
    cwd: fileURLToPath(new URL('../../', import.meta.url)),
    env: {...process.env, VP3_FITNESS_CLIENT_SECRET: 'unconfigured'},
    encoding: 'utf8'
  }));
}
