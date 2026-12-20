import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { withPreviewVisit } from './previewVisit';

function walk(
  id: string,
  visited: Set<string>,
  graph: Record<string, string[]>,
  built: string[],
  cycles: string[],
): 'built' | 'cycle' {
  return withPreviewVisit(
    visited,
    id,
    () => {
      built.push(id);
      for (const next of graph[id] ?? []) {
        walk(next, visited, graph, built, cycles);
      }
      return 'built';
    },
    () => {
      cycles.push(id);
      return 'cycle';
    },
  );
}

describe('withPreviewVisit', () => {
  it('builds a shared upstream once per diamond branch', () => {
    const visited = new Set<string>();
    const built: string[] = [];
    const cycles: string[] = [];
    const status = walk(
      'join',
      visited,
      {
        join: ['left', 'right'],
        left: ['input'],
        right: ['input'],
      },
      built,
      cycles,
    );

    assert.equal(status, 'built');
    assert.deepEqual(cycles, []);
    assert.deepEqual(
      built.filter((id) => id === 'input'),
      ['input', 'input'],
    );
    assert.equal(visited.size, 0);
  });

  it('stops a node that recurses back onto the current path', () => {
    const visited = new Set<string>();
    const built: string[] = [];
    const cycles: string[] = [];
    const status = walk(
      'join',
      visited,
      {
        join: ['filter'],
        filter: ['join'],
      },
      built,
      cycles,
    );

    assert.equal(status, 'built');
    assert.deepEqual(built, ['join', 'filter']);
    assert.deepEqual(cycles, ['join']);
    assert.equal(visited.size, 0);
  });

  it('does not remove a node that is already on the ancestor path', () => {
    const visited = new Set(['ancestor']);
    let stillOnPath = false;
    const status = withPreviewVisit(
      visited,
      'ancestor',
      () => 'built',
      () => {
        stillOnPath = visited.has('ancestor');
        return 'cycle';
      },
    );

    assert.equal(status, 'cycle');
    assert.equal(stillOnPath, true);
    assert.equal(visited.has('ancestor'), true);
  });

  it('releases the current node after an early return so the next branch can build it', () => {
    const visited = new Set<string>();
    const seen: string[] = [];
    withPreviewVisit(
      visited,
      'join',
      () => {
        withPreviewVisit(
          visited,
          'input',
          () => {
            seen.push('left');
            return 'early';
          },
          () => 'cycle',
        );
        assert.equal(visited.has('input'), false);
        return withPreviewVisit(
          visited,
          'input',
          () => {
            seen.push('right');
            return 'built';
          },
          () => {
            seen.push('cycle');
            return 'cycle';
          },
        );
      },
      () => 'cycle',
    );

    assert.deepEqual(seen, ['left', 'right']);
    assert.equal(visited.size, 0);
  });

  it('releases the current node when building throws', () => {
    const visited = new Set<string>();
    assert.throws(
      () =>
        withPreviewVisit(
          visited,
          'left',
          () => {
            throw new Error('preview failed');
          },
          () => 'cycle',
        ),
      /preview failed/,
    );
    assert.equal(visited.has('left'), false);

    const second = withPreviewVisit(
      visited,
      'shared',
      () => 'built',
      () => 'cycle',
    );
    assert.equal(second, 'built');
    assert.equal(visited.size, 0);
  });
});
