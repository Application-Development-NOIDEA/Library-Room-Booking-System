// All photos live here so room images can be replaced without touching booking logic.
import libraryPhoto from './UTM_LIBRARY.webp';
import utmLogo from './utm_logo.webp';
import carrel from './CARREL_ROOM.webp';
import discussion from './DISCUSSION_ROOM.webp';
import seminar from './SEMINAR_ROOM.webp';
import viewing from './VIEWING_ROOM.webp';
import lab from './INFORMATION_LAB.webp';
import study24h from './STUDY_24H.webp';
import lobby from './LOBBY.webp';
import lounge from './LOUNGE.webp';
import exhibition from './EXHIBITION_HALL.webp';

export { libraryPhoto, utmLogo };

// Set reference: false once the corresponding real room image has been added.
const photos = {
  carrel: { src: carrel, reference: false },
  discussion: { src: discussion, reference: false },
  seminar: { src: seminar, reference: true },
  viewing: { src: viewing, reference: true },
  lab: { src: lab, reference: true },
  study_24h: { src: study24h, reference: true },
  lobby: { src: lobby, reference: true },
  lounge: { src: lounge, reference: true },
  exhibition: { src: exhibition, reference: true },
};

export function roomPhotoFor(room) {
  const key = String(room?.id ?? '').toLowerCase();
  if (photos[key]) return photos[key];
  const description = [room?.name, room?.type].join(' ').toLowerCase();
  const matched = [
    ['carrel', /carrel/], ['discussion', /discussion/], ['seminar', /seminar/],
    ['viewing', /viewing/], ['lab', /laborator|information searching|\blab\b/],
    ['study_24h', /24.?hour|24.?h\b/], ['lobby', /lobby/],
    ['lounge', /lounge/], ['exhibition', /exhibition/],
  ].find(([, pattern]) => pattern.test(description));
  return matched ? photos[matched[0]] : { src: discussion, reference: true };
}
