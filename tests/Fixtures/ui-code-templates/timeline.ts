// Template strings that only format values - none of them builds a key.
const title = t('page.timeline', 'title');
const lines = [`@ ${formatTime(row.timeSec)}`];
lines.push(`${durationSecOf.toFixed(1)}s${interval.ongoing ? ' (still active at encounter end)' : ''}`);
lines.push(`${formatTime(bar.startSec)} → ${formatTime(bar.endSec)}`);
lines.push(`${label} (x)`);
lines.push(`${a}_${b}`);
// ...and those that do.
const step = t('page.timeline', `step.${name}.label`);
const id = t('page.timeline', `${kind}.id`);
const label = t('page.timeline', `${kind}Label`);
const nested = t('page.timeline', `mark.${marks.find((m) => { return m.on; })?.key}.hint`);
