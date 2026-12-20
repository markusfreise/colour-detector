// Watercolourlove marketing frames: builds one section per device (iPhone, iPad landscape, Mac)
// with one frame per screen, a headline, a subline and the screenshot as an image fill.
// The screenshots come from the UI (a folder chosen there); a missing one leaves a grey placeholder.

const DEVICES = [
  { key: 'iphone', name: 'iPhone 6.9"', width: 1320, height: 2868, layout: 'portrait' },
  { key: 'ipad', name: 'iPad 13" landscape', width: 2752, height: 2064, layout: 'landscape' },
  { key: 'mac', name: 'Mac', width: 2880, height: 1800, layout: 'landscape' },
];

// File names in each device folder: <key>.png, e.g. screenshots/iphone/1a-photo.png
const SCREENS = [
  {
    key: '1a-photo',
    title: '1a Full UI, photo',
    headline: 'Turn any photo into a painting plan',
    subline: 'Watercolourlove finds the main colours of your picture.',
  },
  {
    key: '1b-simplified',
    title: '1b Full UI, simplified',
    headline: 'Flat, numbered colour areas',
    subline: 'The photo as shapes you can paint, one number per colour.',
  },
  {
    key: '2-mix',
    title: '2 Palette and mix',
    headline: 'Every colour, mixed from your paints',
    subline: 'Which paints, how much of each, how much water.',
  },
  {
    key: '3-settings',
    title: '3 Settings',
    headline: 'You decide how much detail',
    subline: 'Colours, calmer areas, details: set it to the way you paint.',
  },
  {
    key: '4a-paintbox',
    title: '4a Paint box',
    headline: 'Your paint box, your colours',
    subline: 'The recipes use only the paints you own.',
  },
  {
    key: '4b-library',
    title: '4b Library',
    headline: 'Add paints from the big brands',
    subline: 'Pick your colours from the catalogues of known manufacturers.',
  },
];

const COLOURS = {
  background: { r: 0.965, g: 0.953, b: 0.937 },
  headline: { r: 0.12, g: 0.12, b: 0.14 },
  subline: { r: 0.38, g: 0.38, b: 0.42 },
  placeholder: { r: 0.85, g: 0.85, b: 0.86 },
  label: { r: 0.5, g: 0.5, b: 0.52 },
};

const FRAME_GAP = 200;
const SECTION_GAP = 400;
const SECTION_PAD = 200;
const PREFIX = 'Watercolourlove / ';

figma.showUI(__html__, { width: 360, height: 300 });

figma.ui.onmessage = async (message) => {
  if (message.type !== 'build') return;
  try {
    await build(message.files || []);
    figma.notify('Watercolourlove frames created');
    figma.closePlugin();
  } catch (error) {
    figma.ui.postMessage({ type: 'error', text: String(error && error.message ? error.message : error) });
  }
};

async function build(files) {
  await Promise.all([
    figma.loadFontAsync({ family: 'Inter', style: 'Bold' }),
    figma.loadFontAsync({ family: 'Inter', style: 'Regular' }),
  ]);

  // Path -> bytes; paths are like "screenshots/iphone/1a-photo.png" (any parent folders).
  const images = new Map();
  for (const file of files) images.set(file.path.toLowerCase(), new Uint8Array(file.bytes));
  const find = (device, screen) => {
    for (const [path, bytes] of images) {
      const parts = path.split('/');
      const name = parts[parts.length - 1].replace(/\.(png|jpe?g)$/, '');
      if (parts.includes(device) && name === screen) return bytes;
    }
    return null;
  };

  const page = figma.currentPage;
  // A second run replaces what the first one made.
  for (const node of page.children.slice()) {
    if (node.name.startsWith(PREFIX)) node.remove();
  }

  let y = 0;
  const made = [];
  for (const device of DEVICES) {
    const section = figma.createSection();
    section.name = PREFIX + device.name;
    page.appendChild(section);

    let x = SECTION_PAD;
    for (const screen of SCREENS) {
      const frame = makeFrame(device, screen, find(device.key, screen.key));
      section.appendChild(frame);
      frame.x = x;
      frame.y = SECTION_PAD;
      x += device.width + FRAME_GAP;
    }
    section.resizeWithoutConstraints(x - FRAME_GAP + SECTION_PAD, device.height + SECTION_PAD * 2);
    section.x = 0;
    section.y = y;
    y += section.height + SECTION_GAP;
    made.push(section);
  }
  figma.viewport.scrollAndZoomIntoView(made);
}

function makeFrame(device, screen, bytes) {
  const frame = figma.createFrame();
  frame.name = `${device.key} / ${screen.title}`;
  frame.resize(device.width, device.height);
  frame.fills = [{ type: 'SOLID', color: COLOURS.background }];
  frame.clipsContent = true;

  const W = device.width;
  const H = device.height;
  const portrait = device.layout === 'portrait';
  const margin = Math.round(W * (portrait ? 0.08 : 0.05));

  // Text block: on top for both layouts.
  const headlineSize = Math.round(portrait ? W * 0.075 : H * 0.055);
  const sublineSize = Math.round(headlineSize * 0.5);
  const textTop = Math.round(H * (portrait ? 0.06 : 0.06));
  const textWidth = W - margin * 2;

  const headline = text(screen.headline, headlineSize, 'Bold', COLOURS.headline, textWidth);
  headline.name = 'Headline';
  frame.appendChild(headline);
  headline.x = margin;
  headline.y = textTop;

  const subline = text(screen.subline, sublineSize, 'Regular', COLOURS.subline, textWidth);
  subline.name = 'Subline';
  frame.appendChild(subline);
  subline.x = margin;
  subline.y = headline.y + headline.height + Math.round(sublineSize * 0.6);

  // Screenshot box: below the text, to the bottom (on a phone it runs off the bottom edge a little).
  const boxTop = subline.y + subline.height + Math.round(H * (portrait ? 0.04 : 0.05));
  const boxWidth = portrait ? W - margin * 2 : W - margin * 2;
  const boxHeight = portrait ? H - boxTop + Math.round(H * 0.06) : H - boxTop - margin;

  const shot = figma.createRectangle();
  shot.name = `Screenshot ${device.key}/${screen.key}`;
  frame.appendChild(shot);

  let width = boxWidth;
  let height = boxHeight;
  if (bytes) {
    const image = figma.createImage(bytes);
    // Fit the screenshot into the box, keeping its proportions; it hangs from the top of the box.
    const size = imageSize(bytes);
    if (size) {
      const scale = Math.min(boxWidth / size.width, boxHeight / size.height);
      width = Math.round(size.width * scale);
      height = Math.round(size.height * scale);
    }
    shot.fills = [{ type: 'IMAGE', imageHash: image.hash, scaleMode: 'FILL' }];
  } else {
    shot.fills = [{ type: 'SOLID', color: COLOURS.placeholder }];
    const missing = text(`Screenshot missing: screenshots/${device.key}/${screen.key}.png`, sublineSize * 0.7, 'Regular', COLOURS.label, boxWidth - 80);
    missing.name = 'Missing';
    frame.appendChild(missing);
    missing.x = margin + 40;
    missing.y = boxTop + 40;
  }
  shot.resize(width, height);
  shot.x = Math.round((W - width) / 2);
  shot.y = boxTop;
  shot.cornerRadius = Math.round(W * (portrait ? 0.05 : 0.012));
  shot.effects = [{
    type: 'DROP_SHADOW', color: { r: 0, g: 0, b: 0, a: 0.18 }, offset: { x: 0, y: Math.round(W * 0.006) },
    radius: Math.round(W * 0.03), spread: 0, visible: true, blendMode: 'NORMAL',
  }];
  return frame;
}

function text(characters, size, style, color, width) {
  const node = figma.createText();
  node.fontName = { family: 'Inter', style };
  node.fontSize = size;
  node.lineHeight = { value: 118, unit: 'PERCENT' };
  node.fills = [{ type: 'SOLID', color }];
  node.characters = characters;
  node.textAutoResize = 'HEIGHT';
  node.resize(width, node.height);
  return node;
}

// Width and height from the PNG header (IHDR) or a JPEG SOF marker.
function imageSize(bytes) {
  if (bytes[0] === 0x89 && bytes[1] === 0x50) {
    const view = new DataView(bytes.buffer, bytes.byteOffset);
    return { width: view.getUint32(16), height: view.getUint32(20) };
  }
  if (bytes[0] === 0xff && bytes[1] === 0xd8) {
    let i = 2;
    while (i < bytes.length) {
      if (bytes[i] !== 0xff) return null;
      const marker = bytes[i + 1];
      const length = (bytes[i + 2] << 8) + bytes[i + 3];
      if (marker >= 0xc0 && marker <= 0xc3) {
        return { height: (bytes[i + 5] << 8) + bytes[i + 6], width: (bytes[i + 7] << 8) + bytes[i + 8] };
      }
      i += 2 + length;
    }
  }
  return null;
}
