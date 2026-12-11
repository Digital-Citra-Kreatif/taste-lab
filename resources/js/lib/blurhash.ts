const DIGIT_CHARACTERS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz#$%*+,-.:;=?@[]^_{|}~';

const CHAR_LOOKUP = new Map<string, number>();
for (let i = 0; i < DIGIT_CHARACTERS.length; i++) {
    CHAR_LOOKUP.set(DIGIT_CHARACTERS[i]!, i);
}

function decode83(str: string): number {
    let value = 0;
    for (let i = 0; i < str.length; i++) {
        const digit = CHAR_LOOKUP.get(str[i]!);
        if (digit === undefined) {
            throw new Error(`Invalid BlurHash character: ${str[i]}`);
        }
        value = value * 83 + digit;
    }
    return value;
}

function srgbToLinear(value: number): number {
    const v = value / 255;
    return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
}

function linearToSrgb(value: number): number {
    const v = Math.max(0, Math.min(1, value));
    return v <= 0.0031308 ? Math.round(v * 12.92 * 255 + 0.5) : Math.round((1.055 * v ** (1 / 2.4) - 0.055) * 255 + 0.5);
}

function signPow(val: number, exp: number): number {
    return Math.sign(val) * Math.abs(val) ** exp;
}

function decodeDc(value: number): [number, number, number] {
    return [srgbToLinear(value >> 16), srgbToLinear((value >> 8) & 255), srgbToLinear(value & 255)];
}

function decodeAc(value: number, maxValue: number): [number, number, number] {
    const quantR = Math.floor(value / (19 * 19));
    const quantG = Math.floor(value / 19) % 19;
    const quantB = value % 19;

    return [
        signPow((quantR - 9) / 9, 2.0) * maxValue,
        signPow((quantG - 9) / 9, 2.0) * maxValue,
        signPow((quantB - 9) / 9, 2.0) * maxValue,
    ];
}

const dataUrlCache = new Map<string, string>();

export function blurhashToDataUrl(blurhash: string | null | undefined, width = 32, height = 20): string | null {
    if (!blurhash || blurhash.length < 6 || typeof document === 'undefined') {
        return null;
    }

    const cacheKey = `${blurhash}:${width}x${height}`;
    const cached = dataUrlCache.get(cacheKey);
    if (cached) {
        return cached;
    }

    try {
        const sizeFlag = decode83(blurhash[0]!);
        const numY = Math.floor(sizeFlag / 9) + 1;
        const numX = (sizeFlag % 9) + 1;
        const expectedLength = 4 + 2 * numX * numY;

        if (blurhash.length !== expectedLength) {
            return null;
        }

        const quantMax = decode83(blurhash[1]!);
        const maxValue = (quantMax + 1) / 166;
        const colors: Array<[number, number, number]> = new Array(numX * numY);

        colors[0] = decodeDc(decode83(blurhash.slice(2, 6)));
        for (let i = 1; i < colors.length; i++) {
            colors[i] = decodeAc(decode83(blurhash.slice(4 + i * 2, 6 + i * 2)), maxValue);
        }

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            return null;
        }

        const imageData = ctx.createImageData(width, height);
        const pixels = imageData.data;

        for (let y = 0; y < height; y++) {
            for (let x = 0; x < width; x++) {
                let r = 0;
                let g = 0;
                let b = 0;

                for (let j = 0; j < numY; j++) {
                    const cosY = Math.cos((Math.PI * y * j) / height);
                    for (let i = 0; i < numX; i++) {
                        const basis = Math.cos((Math.PI * x * i) / width) * cosY;
                        const color = colors[i + j * numX]!;
                        r += color[0] * basis;
                        g += color[1] * basis;
                        b += color[2] * basis;
                    }
                }

                const idx = 4 * (x + y * width);
                pixels[idx] = linearToSrgb(r);
                pixels[idx + 1] = linearToSrgb(g);
                pixels[idx + 2] = linearToSrgb(b);
                pixels[idx + 3] = 255;
            }
        }

        ctx.putImageData(imageData, 0, 0);
        const url = canvas.toDataURL('image/png');
        dataUrlCache.set(cacheKey, url);
        return url;
    } catch {
        return null;
    }
}
