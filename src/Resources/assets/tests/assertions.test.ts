import { describe, expect, it } from 'vitest';
import { assertionLines } from '../src/lib/assertions';

describe('assertionLines', () => {
  it('formats passed and failed assertions', () => {
    expect(
      assertionLines([
        { type: 'status', operator: 'equals', expected: '200', passed: true },
        { type: 'json_path', target: '$.id', operator: 'exists', expected: null, passed: false, error: 'no_match' },
        { type: 'json_schema', operator: 'valid', passed: false, error: 'schema_mismatch', detail: '/id: type' },
        { type: 'header', target: 'Content-Type', operator: 'contains', expected: 'json', passed: false, actual: 'text/html' },
        { type: 'body', operator: 'not_contains', expected: '', passed: false },
      ]),
    ).toEqual([
      '✓ status equals 200',
      '✗ json_path $.id exists: no_match',
      '✗ json_schema valid: schema_mismatch (/id: type)',
      '✗ header Content-Type contains json (actual: text/html)',
      '✗ body not contains',
    ]);
  });

  it('ignores anything that is not a list of results', () => {
    expect(assertionLines(undefined)).toEqual([]);
    expect(assertionLines({ type: 'status' })).toEqual([]);
    expect(assertionLines([null, 'x', { type: 'status', operator: 'equals' }])).toEqual([]);
  });
});
