const TZ = 'Asia/Kuala_Lumpur';

const LABELS = {
  not_collected: 'Not collected',
  collected: 'Collected',
  returned: 'Returned',
  unknown: 'Not recorded',
};

function formatTime(value) {
  return new Date(value).toLocaleString('en-GB', {
    day: '2-digit', month: 'short', year: 'numeric',
    hour: '2-digit', minute: '2-digit', timeZone: TZ,
  });
}

function staffName(name, id) {
  return name ? (id != null ? `${name} (ID ${id})` : name) : id != null ? `Staff #${id}` : 'Staff not recorded';
}

export default function KeyRecord({ booking: b }) {
  if (b.is_closure) return '—';

  return (
    <div>
      <strong>{LABELS[b.key_status] ?? 'Not recorded'}</strong>
      {b.checked_in_at && (
        <small>Handover: {formatTime(b.checked_in_at)} · {staffName(b.checked_in_by_name, b.checked_in_by)}</small>
      )}
      {b.checked_out_at && (
        <small>Return: {formatTime(b.checked_out_at)} · {staffName(b.checked_out_by_name, b.checked_out_by)}</small>
      )}
    </div>
  );
}
