import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const currentDirectory = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(currentDirectory, '..', '..');
const workflow = JSON.parse(fs.readFileSync(
  path.join(root, 'docs', 'n8n', 'FeliTalk_Agendamentos_Candidate_1.9.5_Controlled_Bridge.json'),
  'utf8',
));
const corpus = JSON.parse(fs.readFileSync(
  path.join(root, 'tests', 'fixtures', 'guided-scheduling-shadow-corpus.json'),
  'utf8',
));
const parserCode = workflow.nodes.find((node) => node.name === 'Temporal Parser')?.parameters?.jsCode;

assert.equal(typeof parserCode, 'string', 'Temporal Parser must exist in the candidate workflow');

const parse = new Function('$json', parserCode);

function assertSubset(actual, expected, prefix = '') {
  for (const [key, value] of Object.entries(expected)) {
    const label = prefix ? `${prefix}.${key}` : key;
    if (Array.isArray(value)) {
      assert.deepEqual(actual[key], value, label);
    } else if (value !== null && typeof value === 'object') {
      assertSubset(actual[key], value, label);
    } else {
      assert.equal(actual[key], value, label);
    }
  }
}

for (const fixture of corpus.cases) {
  test(fixture.id, () => {
    const input = {
      occurred_at: fixture.occurred_at,
      text: fixture.text,
      config: { timezone: corpus.timezone },
      context: { stage: fixture.stage, timezone: corpus.timezone },
    };
    const result = parse(input).json.interpretation;

    assertSubset(result, fixture.expect);
  });
}
