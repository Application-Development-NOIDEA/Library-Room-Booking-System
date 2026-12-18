import { useEffect, useMemo, useState } from "react";
import "./BrowseRooms.css";
import { useAuth } from "../auth/AuthContext";
import RoomNotice from "./RoomNotice";
import RoomList from "./RoomList";

const API_URL = (import.meta.env.VITE_API_URL || "http://127.0.0.1:8000/api").replace(/\/$/, "");
const TYPES = ["All", "Study", "Discussion", "Meeting", "Events"];

// Public room catalogue only; never cache booking availability or user notices.
let roomCache = null;
let roomRequest = null;
function fetchRooms() {
  if (!roomRequest) {
    roomRequest = fetch(`${API_URL}/rooms`, { headers: { Accept: "application/json" } })
      .then((res) => {
        if (!res.ok) throw new Error(`Server replied ${res.status}`);
        return res.json();
      })
      .then((data) => { roomCache = data; return data; })
      .finally(() => { roomRequest = null; });
  }
  return roomRequest;
}

export default function BrowseRooms({ onBook }) {
  const [rooms, setRooms] = useState(() => roomCache ?? []);
  const [loading, setLoading] = useState(() => roomCache === null);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [type, setType] = useState("All");
  const [bookableOnly, setBookableOnly] = useState(false);
  const [notice, setNotice] = useState("");
  const [reloadKey, setReloadKey] = useState(0);
  const { token } = useAuth();
  const [notices, setNotices] = useState({});

  // Known problems per room type. Only a hint, so errors are ignored.
  useEffect(() => {
    if (!token) return undefined;
    let cancelled = false;
    fetch(`${API_URL}/room-notices`, { headers: { Accept: "application/json", Authorization: `Bearer ${token}` } })
      .then((res) => (res.ok ? res.json() : null))
      .then((data) => {
        if (!cancelled && data) setNotices(data.notices ?? {});
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [token, reloadKey]);

  useEffect(() => {
    let cancelled = false;
    setLoading(roomCache === null);
    setError("");

    fetchRooms()
      .then((data) => {
        if (!cancelled) setRooms(data);
      })
      .catch((err) => {
        if (!cancelled) setError(`Could not load rooms (${err.message}). Is the back-end running?`);
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, [reloadKey]);

  const visibleRooms = useMemo(() => {
    const term = search.trim().toLowerCase();
    return rooms.filter((room) => {
      if (type !== "All" && room.type !== type) return false;
      if (bookableOnly && !room.bookable) return false;
      if (term && !`${room.name} ${room.description}`.toLowerCase().includes(term)) return false;
      return true;
    });
  }, [rooms, search, type, bookableOnly]);

  function handleBook(room) {
    if (onBook) {
      onBook(room);
    } else {
      setNotice(`The booking form for "${room.name}" is coming next.`);
    }
  }

  return (
    <div className="browse-rooms">
      <p className="page-eyebrow">STUDENT WORKSPACE</p>
      <h1 className="page-title">Browse Rooms</h1>
      <p className="page-description">
        Explore spaces for individual and group study at Perpustakaan Sultanah Zanariah.
      </p>

      <div className="rooms-toolbar">
        <input
          className="rooms-search"
          type="search"
          placeholder="Search rooms..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <label className="rooms-switch">
          <input
            type="checkbox"
            checked={bookableOnly}
            onChange={(e) => setBookableOnly(e.target.checked)}
          />
          Bookable only
        </label>
      </div>

      <div className="rooms-tabs">
        {TYPES.map((t) => (
          <button
            key={t}
            type="button"
            className={`rooms-tab ${type === t ? "active" : ""}`}
            onClick={() => setType(t)}
          >
            {t}
          </button>
        ))}
      </div>

      {notice && (
        <div className="rooms-notice">
          {notice}
          <button type="button" onClick={() => setNotice("")} aria-label="Dismiss">×</button>
        </div>
      )}

      {error && (
        <div className="rooms-notice">
          {error}
          <button type="button" onClick={() => setReloadKey((k) => k + 1)}>Retry</button>
        </div>
      )}

      {loading ? (
        <p className="rooms-count">Loading rooms...</p>
      ) : (
        <p className="rooms-count">
          {visibleRooms.length} {visibleRooms.length === 1 ? "room" : "rooms"} found
        </p>
      )}

      {!loading && !error && visibleRooms.length === 0 ? (
        <div className="rooms-empty">No rooms match your search. Try another filter.</div>
      ) : (
        <div className="rooms-grid">
          {visibleRooms.map((room) => (
            <article key={room.id} className="room-card">
              <div className="room-card-top">
                <span className={`room-type type-${room.type.toLowerCase()}`}>{room.type}</span>
                <span className={`room-status ${room.bookable ? "bookable" : "walk-in"}`}>
                  {room.bookable ? "Bookable" : "Walk-in / Events"}
                </span>
              </div>

              <h2>{room.name}</h2>
              <p className="room-desc">{room.description}</p>
              <RoomNotice problems={notices[room.id]} />

              <dl className="room-facts">
                <div>
                  <dt>Capacity</dt>
                  <dd>
                    {room.capacity
                      ? `${room.capacity} ${room.capacity === 1 ? "seat" : "seats"}`
                      : "Open area"}
                  </dd>
                </div>
                <div>
                  <dt>Rooms</dt>
                  <dd>{room.total}</dd>
                </div>
                <div>
                  <dt>Slot</dt>
                  <dd>{room.slot}</dd>
                </div>
              </dl>

<div className="room-facilities">
  <h3>Facilities</h3>

  {room.facilities?.length > 0 ? (
    <>
      <ul className="room-facilities-list">
        {room.facilities.map((facility, index) => (
          <li key={`${facility}-${index}`}>
            {facility}
          </li>
        ))}
      </ul>

      <small>
        Facilities may vary between individual rooms.
      </small>
    </>
  ) : (
    <p>Facilities not listed.</p>
  )}
</div>


              {room.id === "carrel" && <RoomList type={room.id} />}
              <button
                type="button"
                className="room-book-btn"
                disabled={!room.bookable}
                onClick={() => handleBook(room)}
              >
                {room.bookable ? "Book this room" : "No booking needed"}
              </button>
            </article>
          ))}
        </div>
      )}
    </div>
  );
}