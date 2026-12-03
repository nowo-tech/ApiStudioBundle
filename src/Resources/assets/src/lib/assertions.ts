/**
 * Assertion results of the request console (1.27.0, spec 004 FR-TEST-002): the server evaluates the endpoint's
 * assertions on the masked answer and returns one entry per assertion (`assertions` of the execute answer, absent
 * when `runner.enabled` is off). Every excerpt is already masked and capped by the server; this module only formats
 * the console log lines (textContent, never HTML).
 */
export type AssertionResult = {
  type: string;
  target?: string | null;
  operator: string;
  expected?: string | null;
  passed: boolean;
  actual?: string | null;
  error?: string | null;
  detail?: string | null;
};

function isResult(value: unknown): value is AssertionResult {
  if (typeof value !== 'object' || value === null) {
    return false;
  }
  const v = value as Record<string, unknown>;

  return typeof v.type === 'string' && typeof v.operator === 'string' && typeof v.passed === 'boolean';
}

/** One log line per assertion: `✓ status equals 200`, `✗ json_path $.id exists: no_match`. Unknown shapes are skipped. */
export function assertionLines(results: unknown): string[] {
  if (!Array.isArray(results)) {
    return [];
  }

  return results.filter(isResult).map((r) => {
    const parts = [r.type];
    if (r.target) {
      parts.push(r.target);
    }
    parts.push(r.operator.replace(/_/g, ' '));
    if (r.expected !== null && r.expected !== undefined && r.expected !== '') {
      parts.push(r.expected);
    }
    let line = `${r.passed ? '✓' : '✗'} ${parts.join(' ')}`;
    if (!r.passed) {
      if (r.error) {
        line += `: ${r.error}${r.detail ? ` (${r.detail})` : ''}`;
      } else if (r.actual !== null && r.actual !== undefined) {
        line += ` (actual: ${r.actual})`;
      }
    }

    return line;
  });
}
