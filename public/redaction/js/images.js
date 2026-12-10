// Choix de fichiers et photos allégées avant tout envoi.

/**
 * Ouvre le sélecteur de l'iPhone (photothèque, appareil photo, fichiers).
 * Renvoie le fichier choisi, ou null si la personne renonce (sur les iOS qui
 * signalent l'annulation ; sinon la promesse reste simplement en attente).
 */
export function pickFile(accept) {
  return new Promise((resolve) => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = accept;
    input.style.display = 'none';
    const done = (file) => {
      input.remove();
      resolve(file);
    };
    input.addEventListener('change', () => done(input.files?.[0] ?? null));
    input.addEventListener('cancel', () => done(null));
    document.body.append(input);
    input.click();
  });
}

/**
 * Comme pickFile, pour plusieurs fichiers à la fois (les images d'un carrousel,
 * dans l'ordre où la personne les a choisies). Liste vide si elle renonce.
 */
export function pickFiles(accept) {
  return new Promise((resolve) => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = accept;
    input.multiple = true;
    input.style.display = 'none';
    const done = (files) => {
      input.remove();
      resolve(files);
    };
    input.addEventListener('change', () => done([...(input.files ?? [])]));
    input.addEventListener('cancel', () => done([]));
    document.body.append(input);
    input.click();
  });
}

function loadImage(blob) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(blob);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      resolve(img);
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new Error('Image illisible.'));
    };
    img.src = url;
  });
}

/**
 * Photo allégée : au plus 1600 px, en JPEG. Safari redresse l'image selon
 * l'orientation de l'appareil à son affichage (le serveur ne lit pas cette
 * information), donc le résultat est déjà dans le bon sens.
 */
export async function compressImage(file, maxSide = 1600, quality = 0.8) {
  const img = await loadImage(file);
  const scale = Math.min(1, maxSide / Math.max(img.naturalWidth, img.naturalHeight));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
  canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
  const context = canvas.getContext('2d');
  // Une image transparente (PNG) deviendrait noire en JPEG.
  context.fillStyle = '#fff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(img, 0, 0, canvas.width, canvas.height);

  return new Promise((resolve, reject) => {
    canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('Image impossible à préparer.'))), 'image/jpeg', quality);
  });
}

/** Choisit une photo et l'allège ; null si la personne renonce. */
export async function pickPhoto() {
  const file = await pickFile('image/*');
  return file ? compressImage(file) : null;
}

export function blobToDataUrl(blob) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(blob);
  });
}

/** data:image/jpeg;base64,… → Blob (sans fetch : la politique de sécurité n'autorise que le site). */
export function dataUrlToBlob(dataUrl) {
  const [head, body] = dataUrl.split(',');
  const mime = /data:([^;]+)/.exec(head)?.[1] ?? 'image/jpeg';
  const binary = atob(body);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return new Blob([bytes], { type: mime });
}
