import { useEffect, useRef, useState } from 'react';
import jsQR from 'jsqr';

// Camera QR scanning that works in every browser (Chrome on Windows included):
// each video frame is drawn on a canvas and decoded with jsQR.
export default function CameraQrScanner({ onCode }) {
  const video = useRef(null);
  const [active, setActive] = useState(false);
  const [error, setError] = useState('');

  // Always call the latest callback without restarting the camera on every render
  const handler = useRef(onCode);
  useEffect(() => {
    handler.current = onCode;
  }, [onCode]);

  useEffect(() => {
    if (!active) return undefined;

    let cancelled = false;
    let stream;
    let frame;
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });

    async function start() {
      try {
        if (!navigator.mediaDevices?.getUserMedia) {
          throw new Error('This browser cannot open the camera. Use Chrome or Edge on localhost or HTTPS.');
        }

        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        if (cancelled) {
          stream.getTracks().forEach((track) => track.stop());
          return;
        }

        video.current.srcObject = stream;
        await video.current.play();

        const scan = () => {
          if (cancelled) return;

          const el = video.current;
          if (el && el.readyState >= 2 && el.videoWidth) {
            // Shrink big frames: faster, and still sharp enough for a QR code
            const scale = Math.min(1, 640 / el.videoWidth);
            canvas.width = Math.floor(el.videoWidth * scale);
            canvas.height = Math.floor(el.videoHeight * scale);
            context.drawImage(el, 0, 0, canvas.width, canvas.height);

            const image = context.getImageData(0, 0, canvas.width, canvas.height);
            const result = jsQR(image.data, image.width, image.height);

            if (result?.data) {
              handler.current(result.data);
              setActive(false);
              return;
            }
          }
          frame = requestAnimationFrame(scan);
        };

        frame = requestAnimationFrame(scan);
      } catch (err) {
        if (!cancelled) {
          const messages = {
            NotAllowedError: 'Camera permission is blocked. Click the lock icon in the address bar, allow the camera, then reload the page.',
            NotFoundError: 'No camera was found on this device.',
            NotReadableError: 'The camera is being used by another app or tab. Close it (Zoom, Teams, Camera app) and try again.',
            OverconstrainedError: 'This camera does not support the requested settings.',
            SecurityError: 'The camera only works on localhost or HTTPS.',
          };
          setError(messages[err.name] ?? err.message);
          setActive(false);
        }
      }
    }

    start();

    return () => {
      cancelled = true;
      if (frame) cancelAnimationFrame(frame);
      if (stream) stream.getTracks().forEach((track) => track.stop());
      if (video.current) video.current.srcObject = null;
    };
  }, [active]);

  return (
    <div className="staff-camera">
      <button
        className="staff-secondary"
        type="button"
        onClick={() => {
          setError('');
          setActive((a) => !a);
        }}
      >
        {active ? 'Stop Camera' : 'Scan QR with Camera'}
      </button>

      {active && (
        <video
          ref={video}
          muted
          playsInline
          className="staff-camera-video"
          aria-label="Camera preview for scanning QR codes"
        />
      )}

      {error && <p className="staff-muted" role="alert">{error}</p>}
    </div>
  );
}