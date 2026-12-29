"""Run the two local Phase 1 checkouts together. Requires PHP/SQLite, Node and Playwright."""
from concurrent.futures import ThreadPoolExecutor
import os
from pathlib import Path
import re
import subprocess
import sys

VP3 = Path(__file__).resolve().parents[1]
STORE = Path(sys.argv[1]).resolve() if len(sys.argv) == 2 else VP3.parent / 'stoneward'
CLOUD_TESTS = """\
advertising-campaigns-v1.php
agent-catch-up-v1.php
agent-commerce-v800-contract.mjs
agent-initiative-readiness-v1.php
commerce-appointment-recovery-pa2.php
commerce-checkout-creation-pa2.php
commerce-checkout-open-clock-v1.php
commerce-payment-v1-contract.mjs
commerce-projection-recovery-pa2.php
commerce-provider-evidence-pa2.php
commerce-recovery-pa2.php
music-connect-domain-v2.php
music-connect-tools.php
music-connect-v2.php
music-edition-batch.php
music-edition-commerce-v1.php
music-edition-policy-v1.php
music-provider-catalog-sync-v1.php
music-provider-concurrency-v1.php
music-provider-hosted-v1.php
music-provider-management-v1.php
music-provider-playback-v1.php
music-provider-publish-v1.php
music-provider-publishing-grant-v1.php
music-site-connect-v1.php
profile-checkout-status-pa2.php
profile-commerce-delivery-v1120-contract.mjs
profile-commerce-followthrough-ref-v1.php
profile-commerce-followthrough-v1.php
profile-commerce-lifecycle-v1100-contract.mjs
profile-commerce-products-shell-v1310-contract.mjs
profile-commerce-refund-requests-v1110-contract.mjs
profile-commerce-secure-file-v1130-contract.mjs
profile-commerce-seller-alert-v1140-contract.mjs
profile-commerce-v900-contract.mjs
profile-conversation-checkout-pa5.php
profile-webmcp-commerce-v160.php
music-provider-api-v1.mjs
vp3-ownership-policy.php
""".splitlines()
STORE_TESTS = """\
section72b-vinyl-snapshot.php
section72c-payment-unlocks.php
section72d-agent-upgrades.php
section72e-exact-lookup.php
section75a-stripe-store.php
section75b-stripe-refunds.php
section75b-stripe-signature.php
section75c-reconciliation.php
section75d-stock-replay.php
section75e-provider-mode.php
section75e2-provider-contract.php
section75e3-payment-ledger.php
section75e5-stripe-onboarding.php
section75e6-single-merchant.php
section75e8-stripe-order-isolation.php
section76-commerce-operations.php
section76b-dual-agent-commerce.php
section77-commerce-readiness.php
section78-customer-commerce.php
section79-agent-commerce-triage.php
section84b1-cloud-homeworker.php
section84b3-print-licenses.php
section84b5-media-transfer.php
section84b6-homeserver-user-consent.php
section84b7-homeserver-music.php
vp3-ownership-policy.php
vp3-ownership-store.php
vp3-music-core.php
vp3-music-export-source.php
vp3-music-playlists.php
vp3-music-connect.php
canvas-account-data.php
v1340-section41-account-privacy.php
section42-ops-privacy.php
""".splitlines()


def head(repo):
    return subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=repo, text=True).strip()


def checks(repo, names):
    for name in names:
        command = {'php': 'php', 'mjs': 'node', 'py': sys.executable}[name.rsplit('.', 1)[1]]
        yield repo, [command, 'tests/' + name]


def combined():
    yield STORE, ['bash', 'tests/vp3-verified-pair.sh']
    yield STORE, ['php', 'tests/vp3-managed-full-copy.php', str(VP3), '--mapping']
    for _ in range(30):
        yield VP3, ['php', 'tests/vp3-ownership-pair.php', str(STORE)]


def browsers():
    for repo in (VP3, STORE):
        yield from checks(repo, ['edition-ownership-ui.py'])
    yield from checks(VP3, ['music-edition-reader.py'])
    yield VP3, [sys.executable, 'tests/vp3-ownership-offline.py', str(STORE)]
    yield from checks(STORE, ['vp3-connect-ui.py'])


def run_group(group):
    count = 0
    for repo, args in group:
        result = subprocess.run(args, cwd=repo, env=environment, text=True, timeout=240,
                                stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        output = result.stdout
        if result.returncode or not output.strip() or re.search(
                r'(?im)^(?:PHP )?(?:fatal error|warning|parse error|traceback|fail(?:ed)?|skip(?:ped)?)\b', output):
            raise RuntimeError(f'{repo.name} {args} exited {result.returncode}\n{output[-3000:]}')
        print('PASS', repo.name, *args[1:], flush=True)
        count += 1
    return count


if __name__ == '__main__':
    if len(sys.argv) > 2 or not (STORE / 'api' / 'vp3-edition-store.php').is_file():
        sys.exit('Pass the matching Stoneward development checkout as the only argument.')
    if any(os.getenv(key) for key in ['MUSIC_TEST_MYSQL_DSN', 'MUSIC_LISTENING_TEST_DB', 'PYTHONOPTIMIZE']):
        sys.exit('Use isolated local SQLite fixtures with Python assertions enabled.')
    environment = dict(os.environ, VP3_TEST_REPOSITORY=str(VP3), VP3_TEST_REVISION=head(VP3),
                       PYTHONDONTWRITEBYTECODE='1')
    print('VP3', head(VP3), 'Stoneward', head(STORE), 'using current working trees', flush=True)
    groups = [checks(VP3, CLOUD_TESTS), checks(STORE, STORE_TESTS), combined(), browsers()]
    with ThreadPoolExecutor(max_workers=len(groups)) as pool:
        results = list(pool.map(run_group, groups))
    print('Phase 1 complete', sum(results), 'successful invocations including 30 paired race rounds', results)
