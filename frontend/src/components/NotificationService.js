
const API_URL = (
  import.meta.env.VITE_API_URL ||
  "http://127.0.0.1:8000/api"
).replace(/\/$/, "");

const pendingNotificationRequests = new Map();

export function fetchNotifications(token) {
  if (pendingNotificationRequests.has(token)) {
    return pendingNotificationRequests.get(token);
  }

  const pending = requestNotifications(token).finally(() => {
    pendingNotificationRequests.delete(token);
  });

  pendingNotificationRequests.set(token, pending);

  return pending;
}

async function requestNotifications(token) {
  const response = await fetch(`${API_URL}/notifications`, {
    headers: {
      Accept: "application/json",
      Authorization: `Bearer ${token}`,
    },
  });

  if (!response.ok) {
    throw new Error(`Request failed (${response.status})`);
  }

  return response.json();
}
