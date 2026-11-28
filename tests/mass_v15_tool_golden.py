"""Verify recovered implementation against exact project v1.5 tool fixtures, not provider or release gates."""
import hashlib,json,subprocess,zipfile
from pathlib import Path
root=Path(__file__).resolve().parents[1]
archive=root/'SOURCE_OF_TRUTH_REFERENCE/OverseasJob_v1.5_Complete_AI_Agent_Project_Pack.zip'
assert hashlib.sha256(archive.read_bytes()).hexdigest()=='645b0a55fe87362b289a4dc9197a56ff4945db6710450edd3599cff66d1efb85'
with zipfile.ZipFile(archive) as z:
    assert z.testzip() is None
    fixtures=json.loads(z.read('OverseasJob_v1.5_Canonical/18_TEST_FIXTURES.json'))
assert fixtures['version']=='1.5'
subprocess.run(['node',str(root/'tests/canonical_tool_fixtures.mjs')],input=json.dumps(fixtures['tool_expected']),text=True,check=True,timeout=30)
print('PASS exact project v1.5 golden tool fixtures (not full canonical conformance)')
