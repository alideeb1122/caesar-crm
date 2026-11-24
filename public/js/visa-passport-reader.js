/*
 * VISA-PASSPORT-READER: optional on-device reading of one traveler's passport number on the new Visa request form.
 * The chosen JPEG/PNG photo or PDF is read in this browser only, with the self-hosted PDF.js and Tesseract.js files named in
 * the panel's data-assets: nothing is uploaded, stored, cached or attached, and the file control has no name, so the request
 * form never posts it. A number is offered only when exactly one standard two-line TD3 machine zone passes all of its check
 * digits and structure and no other zone read closely fails them; it is exactly that zone's document number, written only
 * into the chosen traveler's existing field, and only when the employee applies it.
 * Without this file, an asset, or a capable browser, the panel stays hidden or says so, and manual entry is unchanged.
 */
(function (root) {
    'use strict';

    /** Fixed bounds for one reading: file bytes, decoded image pixels, PDF pages, OCR canvas edge and total time. */
    var LIMITS = { bytes: 10 * 1024 * 1024, pixels: 40000000, pages: 3, edge: 2400, runtimeMs: 90000 };
    var MRZ_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<';
    var WEIGHTS = [7, 3, 1];
    /**
     * Passport photos and scans commonly show the data page in only part of the frame, with other scripts and decoration
     * above it (the brief's own Syrian example: data page mostly in the lower half). Each tier reads a shorter, lower slice
     * at its own resolution, stopping at the first tier that reads any machine-zone-shaped pair at all; a later, tighter
     * slice both excludes that unrelated content and renders at a higher effective resolution for the same pixel bound.
     * The last, tightest tier also asks Tesseract to assume one uniform text block instead of segmenting a whole page.
     */
    var CROP_TIERS = [{ top: 0, mode: null }, { top: 0.45, mode: null }, { top: 0.75, mode: '6' }];
    /**
     * A photo taken from further away puts small machine zones anywhere in the frame (a booklet above a plain table has
     * them barely past the middle), where the fixed slices see their lines but are too coarse to read them. Every line
     * those slices saw that looks like a zone line, away from any zone they verified, becomes a candidate (OCR lines are
     * first split where a word gap exceeds `gap` line heights, as side-by-side pages can be read as one line). Nearby lines
     * are merged into one region and at most `regions` regions per page are re-read, each cropped closely, enlarged until a
     * zone line spans about `lineWidth` pixels (at most `zoom` times the fixed slices' limit, within the canvas edge bound) and turned level by the
     * skew of the baselines Tesseract measured (at most `tilt` radians). A re-read is held to the same strict checks and
     * only adds evidence: a second zone found this way, or one read there that still fails its checks, makes the whole
     * reading ambiguous rather than being skipped.
     */
    var SEARCH = { regions: 4, lineWidth: 1400, zoom: 4, tilt: 0.2, gap: 3 };

    /** ICAO 9303 check digit: 0-9 as is, A-Z as 10-35, '<' as 0, weights 7-3-1, modulo 10. */
    function checkDigit(text) {
        var sum = 0;
        for (var index = 0; index < text.length; index++) {
            var code = text.charCodeAt(index);
            var value = code >= 48 && code <= 57 ? code - 48 : (code >= 65 && code <= 90 ? code - 55 : (code === 60 ? 0 : -1));
            if (value < 0) {
                return -1;
            }
            sum += value * WEIGHTS[index % 3];
        }
        return sum % 10;
    }

    function verified(field, digit) {
        return /^[0-9]$/.test(digit) && checkDigit(field) === Number(digit);
    }

    function plausibleDate(text) {
        var month = Number(text.slice(2, 4));
        var day = Number(text.slice(4, 6));
        return /^[0-9]{6}$/.test(text) && month >= 1 && month <= 12 && day >= 1 && day <= 31;
    }

    /**
     * One TD3 pair as printed: line 1 'P', a type letter or filler (Syrian 'PN' included), issuing state and names; line 2 with
     * the document number and every check digit. Returns the number without trailing fillers, or null. Nothing is corrected:
     * a misread letter or digit fails a check digit and the pair is refused.
     *
     * Line 1 holds no checked value (only names and padding), so a couple of characters of width here is read loosely: a
     * single OCR character dropped or doubled in a long run of filler characters must not by itself hide a pair whose
     * number, dates and check digits below all still verify exactly. Line 2 is never loosened: every one of its 44
     * characters, every date and every check digit must match precisely, or the pair is refused.
     */
    function td3(first, second) {
        if (!/^P[A-Z<]{4}[A-Z<]{35,43}$/.test(first) || !/^[A-Z0-9<]{44}$/.test(second)) {
            return null;
        }
        var number = second.slice(0, 9);
        var birth = second.slice(13, 19);
        var expiry = second.slice(21, 27);
        var optional = second.slice(28, 42);
        var ok = verified(number, second.charAt(9))
            && /^[A-Z<]{3}$/.test(second.slice(10, 13))
            && plausibleDate(birth) && verified(birth, second.charAt(19))
            && /^[MFX<]$/.test(second.charAt(20))
            && plausibleDate(expiry) && verified(expiry, second.charAt(27))
            && (second.charAt(42) === '<' ? /^<{14}$/.test(optional) : verified(optional, second.charAt(42)))
            && verified(number + second.charAt(9) + second.slice(13, 20) + second.slice(21, 43), second.charAt(43));
        var shown = number.replace(/<+$/, '');
        // A filler inside the number would need the TD1 long-number extension, which TD3 does not define.
        return ok && /^[A-Z0-9]{6,9}$/.test(shown) ? shown : null;
    }

    function compact(line) {
        return String(line).toUpperCase().replace(/\s+/g, '');
    }

    /**
     * Adds every verified pair among consecutive non-empty lines to the found map (keyed by the whole verified line 2, so the
     * same zone read twice counts once) and returns how many machine-zone-shaped pairs failed verification. Both lines of
     * each verified pair are also added to the optional `verified` set.
     */
    function collect(lines, found, verified) {
        var clean = (Array.isArray(lines) ? lines : []).map(compact).filter(function (line) { return line !== ''; });
        var refused = 0;
        for (var index = 0; index + 1 < clean.length; index++) {
            if (clean[index].charAt(0) !== 'P' || clean[index].length < 40 || clean[index + 1].length < 40) {
                continue;
            }
            var number = td3(clean[index], clean[index + 1]);
            if (number === null) {
                refused += 1;
            } else {
                found.set(clean[index + 1], number);
                if (verified) {
                    verified.add(clean[index]).add(clean[index + 1]);
                }
            }
        }
        return refused;
    }

    /**
     * A line of text the OCR placed on the page that could be one line of a machine zone it misread: long, from the zone's
     * alphabet only, with a filler run (line 1 always separates surname and given names with one) or a few fillers. Merely
     * a place to look again, never a reading.
     */
    function zoneLike(text) {
        var line = compact(text);
        return line.length >= 20 && /^[A-Z0-9<]+$/.test(line) && (line.indexOf('<<') !== -1 || (line.match(/</g) || []).length >= 3);
    }

    /**
     * One OCR line (Tesseract's line JSON) as boxes in picture pixels, each with the line's baseline slope, split where the
     * gap between two words exceeds SEARCH.gap line heights: two pages or booklets side by side can be read as one line.
     */
    function segments(line) {
        var box = line.bbox;
        var base = line.baseline || {};
        var slope = base.x1 > base.x0 ? (base.y1 - base.y0) / (base.x1 - base.x0) : 0;
        var gap = SEARCH.gap * Math.max(1, box.y1 - box.y0);
        var words = (line.words || []).filter(function (word) { return word && word.bbox; });
        if (!words.length) {
            return [{ text: String(line.text || ''), left: box.x0, top: box.y0, right: box.x1, bottom: box.y1, slope: slope }];
        }
        var parts = [];
        words.forEach(function (word) {
            var last = parts[parts.length - 1];
            if (!last || word.bbox.x0 - last.right > gap) {
                parts.push({ text: String(word.text || ''), left: word.bbox.x0, top: word.bbox.y0, right: word.bbox.x1, bottom: word.bbox.y1, slope: slope });
                return;
            }
            last.text += ' ' + String(word.text || '');
            last.left = Math.min(last.left, word.bbox.x0);
            last.top = Math.min(last.top, word.bbox.y0);
            last.right = Math.max(last.right, word.bbox.x1);
            last.bottom = Math.max(last.bottom, word.bbox.y1);
        });
        return parts;
    }

    /** Two boxes (in page pixels) on one zone: overlapping across by half the narrower one, at most 3 line heights apart. */
    function sameZone(a, b) {
        var across = Math.min(a.right, b.right) - Math.max(a.left, b.left);
        var apart = Math.max(a.top, b.top) - Math.min(a.bottom, b.bottom);
        var line = Math.max(1, Math.min(a.bottom - a.top, b.bottom - b.top));
        return across >= Math.min(a.right - a.left, b.right - b.left) / 2 && apart <= 3 * line;
    }

    /**
     * Candidate regions, in fractions of the page, from the lines (boxes in page pixels, each with its baseline slope) that
     * looked like a zone line, leaving out any on a zone already verified there (`settled`). Lines of one zone are merged,
     * widest first so a broken-up line joins its whole neighbour. A line read only in part (OCR often drops a long filler
     * run, or reads it as fewer fillers, which only overstates the pitch) still bounds its zone's character pitch from
     * above, so the narrowest pitch of a zone's lines is used; both TD3 lines start at the zone's left edge with 44
     * characters, so each region reaches right to that full estimated length. It is widened by a margin of line heights so the other
     * line of its zone and a tilted line's ends stay inside, and carries its lines' mean skew (bounded by SEARCH.tilt) so it
     * can be drawn level. Regions holding the most lines come first; at most SEARCH.regions.
     */
    function candidates(boxes, settled, width, height) {
        var zones = [];
        boxes.filter(function (box) {
            return zoneLike(box.text) && !settled.some(function (done) { return sameZone(done, box); });
        }).sort(function (a, b) { return (b.right - b.left) - (a.right - a.left); }).forEach(function (box) {
            var pitch = (box.right - box.left) / compact(box.text).length;
            var zone = zones.find(function (other) { return sameZone(other, box); });
            if (!zone) {
                zones.push({ left: box.left, right: box.right, top: box.top, bottom: box.bottom, line: box.bottom - box.top, pitch: pitch, slope: box.slope || 0, lines: 1 });
                return;
            }
            zone.left = Math.min(zone.left, box.left);
            zone.right = Math.max(zone.right, box.right);
            zone.top = Math.min(zone.top, box.top);
            zone.bottom = Math.max(zone.bottom, box.bottom);
            zone.line = Math.min(zone.line, box.bottom - box.top);
            zone.pitch = Math.min(zone.pitch, pitch);
            zone.slope = (zone.slope * zone.lines + (box.slope || 0)) / (zone.lines + 1);
            zone.lines += 1;
        });
        return zones.sort(function (a, b) { return b.lines - a.lines; }).slice(0, SEARCH.regions).map(function (zone) {
            var line = Math.max(1, zone.line);
            var span = Math.max(zone.right - zone.left, 44 * zone.pitch, 1);
            var left = Math.max(0, zone.left - 2 * line);
            var top = Math.max(0, zone.top - 3 * line);
            var right = Math.min(width, zone.left + span + 2 * line);
            var bottom = Math.min(height, zone.bottom + 3 * line);
            var angle = Math.max(-SEARCH.tilt, Math.min(SEARCH.tilt, Math.atan(zone.slope)));
            return { left: left / width, top: top / height, width: (right - left) / width, height: (bottom - top) / height, line: span / width, angle: angle };
        });
    }

    /**
     * Canvas scale for one region of a page of the given size: at most `cap` (the page kind's own enlargement limit) for a
     * fixed slice, or for a candidate enough to make its zone line about SEARCH.lineWidth pixels wide, at most SEARCH.zoom
     * times `cap`; always within the canvas edge bound.
     */
    function regionScale(region, width, height, cap) {
        var wanted = region.line ? Math.min(cap * SEARCH.zoom, SEARCH.lineWidth / (region.line * width)) : cap;
        return Math.min(wanted, LIMITS.edge / Math.max(region.width * width, region.height * height));
    }

    /**
     * Exactly one verified zone is a suggestion; none or several is never one. `competing` counts other places where a
     * machine-zone-shaped pair was read but did not verify even when looked at closely: with one verified zone, that is
     * another passport that cannot be ruled out, so no number is suggested either.
     */
    function decide(found, refused, competing) {
        var numbers = Array.from(found.values());
        if (numbers.length === 1 && !competing) {
            return { status: 'found', number: numbers[0] };
        }
        return { status: numbers.length > 0 ? 'many' : (refused > 0 ? 'unverified' : 'none') };
    }

    /** Puts the centre of a region (fractions of a page drawn `width` × `height`) on the canvas centre, turned level. */
    function place(context, picture, region, width, height) {
        // The corners a turn brings in from outside the page are plain white, like a quiet zone, never transparent black.
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, picture.width, picture.height);
        context.translate(picture.width / 2, picture.height / 2);
        context.rotate(-(region.angle || 0));
        context.translate(-(region.left + region.width / 2) * width, -(region.top + region.height / 2) * height);
    }

    function contrastThreshold(histogram, total, sum) {
        var darkCount = 0;
        var darkSum = 0;
        var best = 0;
        var cutoff = null;
        for (var level = 0; level < histogram.length; level++) {
            darkCount += histogram[level];
            darkSum += level * histogram[level];
            var lightCount = total - darkCount;
            if (darkCount && lightCount) {
                var distance = darkSum / darkCount - (sum - darkSum) / lightCount;
                var separation = darkCount * lightCount * distance * distance;
                if (separation > best) {
                    best = separation;
                    cutoff = level;
                }
            }
        }
        return cutoff;
    }

    function boostScanContrast(context, picture) {
        var image = context.getImageData(0, 0, picture.width, picture.height);
        var pixels = image.data;
        var histogram = new Uint32Array(256);
        var sum = 0;
        for (var i = 0; i < pixels.length; i += 4) {
            var gray = (77 * pixels[i] + 150 * pixels[i + 1] + 29 * pixels[i + 2]) >> 8;
            pixels[i] = gray;
            histogram[gray] += 1;
            sum += gray;
        }
        var cutoff = contrastThreshold(histogram, pixels.length / 4, sum);
        if (cutoff === null) {
            return;
        }
        for (var j = 0; j < pixels.length; j += 4) {
            pixels[j] = pixels[j + 1] = pixels[j + 2] = pixels[j] <= cutoff ? 0 : 255;
        }
        context.putImageData(image, 0, 0);
    }

    /** The real file kind from its first bytes; the name and the browser's type are never trusted. */
    function sniff(bytes) {
        if (bytes.length >= 3 && bytes[0] === 0xFF && bytes[1] === 0xD8 && bytes[2] === 0xFF) {
            return 'jpeg';
        }
        if (bytes.length >= 8 && [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A].every(function (value, index) { return bytes[index] === value; })) {
            return 'png';
        }
        var head = String.fromCharCode.apply(null, Array.prototype.slice.call(bytes, 0, Math.min(bytes.length, 1024)));
        return head.indexOf('%PDF-') !== -1 ? 'pdf' : null;
    }

    /** Pixel size from the PNG header or the first JPEG frame header, read before anything is decoded; null when damaged. */
    function imageSize(kind, bytes) {
        var word = function (at) { return (bytes[at] << 8) | bytes[at + 1]; };
        if (kind === 'png') {
            var size = bytes.length >= 24 ? { width: ((bytes[16] << 24) | (bytes[17] << 16) | word(18)) >>> 0, height: ((bytes[20] << 24) | (bytes[21] << 16) | word(22)) >>> 0 } : null;
            return size && size.width > 0 && size.height > 0 ? size : null;
        }
        for (var at = 2; at + 9 < bytes.length;) {
            if (bytes[at] !== 0xFF) {
                return null;
            }
            var marker = bytes[at + 1];
            if (marker === 0xFF) {
                at += 1;
                continue;
            }
            if (marker >= 0xC0 && marker <= 0xCF && [0xC4, 0xC8, 0xCC].indexOf(marker) === -1) {
                var frame = { width: word(at + 7), height: word(at + 5) };
                return frame.width > 0 && frame.height > 0 ? frame : null;
            }
            if (marker === 0xD9 || marker === 0xDA) {
                return null;
            }
            at += 2 + word(at + 2);
        }
        return null;
    }

    /** A thrown reading outcome; anything else thrown is reported as a damaged or unreadable file. */
    function Outcome(status) {
        this.status = status;
    }

    /** A packaged library or worker that did not start: the reader failed, not the file. */
    function unavailable() {
        return new Outcome('unavailable');
    }

    /**
     * The on-device reader. Libraries load on first use from the packaged paths only; every PDF.js and OCR worker belongs to
     * one reading and is ended when it finishes, fails, times out or is cancelled.
     */
    function createEngine(win, assets) {
        var doc = win.document;
        var pdfjs = null;
        var tesseract = null;

        var loadPdfjs = function () {
            if (!pdfjs) {
                pdfjs = import(assets.pdf).then(function (library) {
                    library.GlobalWorkerOptions.workerSrc = assets.pdfWorker;
                    return library;
                }, function () { throw unavailable(); });
                pdfjs.catch(function () { pdfjs = null; });
            }
            return pdfjs;
        };
        var loadTesseract = function () {
            if (!tesseract) {
                tesseract = new Promise(function (resolve, reject) {
                    var script = doc.createElement('script');
                    script.src = assets.ocr;
                    script.async = true;
                    script.onload = function () { return win.Tesseract && typeof win.Tesseract.createWorker === 'function' ? resolve(win.Tesseract) : reject(unavailable()); };
                    script.onerror = function () { script.remove(); reject(unavailable()); };
                    doc.head.appendChild(script);
                });
                tesseract.catch(function () { tesseract = null; });
            }
            return tesseract;
        };

        var canvas = function (width, height) {
            var element = doc.createElement('canvas');
            element.width = Math.max(1, Math.round(width));
            element.height = Math.max(1, Math.round(height));
            return element;
        };
        var release = function (element) {
            element.width = 0;
            element.height = 0;
        };

        /**
         * Recognizes MRZ characters only; `mode` is a Tesseract page segmentation mode, or null for its default. Resolves to
         * the text lines and the line boxes (see segments) in picture pixels.
         */
        var recognize = function (job, picture, mode) {
            if (!job.ocr) {
                job.ocr = job.guard(loadTesseract()).then(function (library) {
                    var starting = Promise.resolve().then(function () {
                        return library.createWorker('eng', 1, {
                            workerPath: assets.ocrWorker, corePath: assets.ocrCore, langPath: assets.ocrLang, workerBlobURL: false,
                            cacheMethod: 'none', gzip: true, logger: function () {}, errorHandler: function () {}
                        });
                    }).catch(function () { throw unavailable(); });
                    // The worker is created once per reading, never cached or kept; it is ended with this job either way.
                    return job.own(starting, function (worker) { return worker.terminate(); }).then(function (worker) {
                        // MRZ text is not English prose: Tesseract's English dictionaries only push its guesses toward
                        // ordinary words, which never helps and can only replace a correctly read character.
                        return worker.reinitialize('eng', 1, { load_system_dawg: '0', load_freq_dawg: '0', load_punc_dawg: '0', load_number_dawg: '0', load_unambig_dawg: '0', load_bigram_dawg: '0' }).then(function () { return worker; });
                    });
                });
            }
            return job.guard(job.ocr.then(function (worker) {
                return worker.setParameters({ tessedit_char_whitelist: MRZ_CHARS, user_defined_dpi: '300', tessedit_pageseg_mode: mode || '3' })
                    .then(function () { return worker.recognize(picture, {}, { text: true, blocks: true }); });
            })).then(function (result) {
                var data = result && result.data || {};
                var boxes = [];
                (data.blocks || []).forEach(function (block) {
                    (block.paragraphs || []).forEach(function (paragraph) {
                        (paragraph.lines || []).forEach(function (line) {
                            if (line && line.bbox) {
                                boxes = boxes.concat(segments(line));
                            }
                        });
                    });
                });
                return { lines: String(data.text || '').split(/\r\n|\r|\n/), boxes: boxes };
            });
        };

        /**
         * Reads one page image of the given size into `found`; resolves to how many machine-zone-shaped pairs failed
         * verification (`refused`) and how many candidate regions still held only such failing pairs when looked at closely
         * (`competing`). The fixed slices run first and stop at the first one that verifies a zone; then every candidate
         * region from lines they saw away from a verified zone is re-read, so a second zone is never skipped.
         * `render(region)` draws a region (fractions of the page) onto a new canvas at regionScale.
         */
        var readPage = function (job, found, size, render) {
            var outcome = { refused: 0, competing: 0 };
            var verified = new Set();
            var seen = [];
            var read = function (region, mode) {
                return render(region).then(function (picture) {
                    return recognize(job, picture, mode).then(function (result) {
                        var x = region.width * size.width / picture.width;
                        var y = region.height * size.height / picture.height;
                        release(picture);
                        var mine = new Set();
                        var failed = collect(result.lines, found, mine);
                        outcome.refused += failed;
                        mine.forEach(function (line) { verified.add(line); });
                        return {
                            verified: mine.size > 0,
                            doubt: failed > 0 && mine.size === 0,
                            // Unrotated regions only (the fixed slices): their picture maps straight back onto the page.
                            boxes: result.boxes.map(function (box) {
                                return {
                                    text: box.text, slope: box.slope, left: region.left * size.width + box.left * x, right: region.left * size.width + box.right * x,
                                    top: region.top * size.height + box.top * y, bottom: region.top * size.height + box.bottom * y
                                };
                            })
                        };
                    });
                });
            };
            var each = function (list, work) {
                return list.reduce(function (chain, item) { return chain.then(function () { return work(item); }); }, Promise.resolve());
            };
            var readCandidate = function (region) {
                return read(region, '6').then(function (first) {
                    if (first.verified || !size.retryCandidate) {
                        return first.doubt;
                    }
                    // Thin strokes in PDF scans can disappear after resampling. Try direct rendering and, if
                    // needed, a high-contrast deskewed crop. A retry never changes the checksum rules.
                    var direct = Object.assign({}, region, { angle: 0, directPdf: true });
                    return read(direct, '6').then(function (retry) {
                        if (retry.verified || (!first.doubt && !retry.doubt)) {
                            return false;
                        }
                        var contrast = Object.assign({}, region, { contrastPdf: true });
                        return read(contrast, '6').then(function (last) { return !last.verified; });
                    });
                });
            };
            return each(CROP_TIERS, function (tier) {
                return found.size > 0 ? null : read({ left: 0, top: tier.top, width: 1, height: 1 - tier.top }, tier.mode).then(function (result) {
                    seen = seen.concat(result.boxes);
                });
            }).then(function () {
                var settled = seen.filter(function (box) { return verified.has(compact(box.text)); });
                return each(candidates(seen, settled, size.width, size.height), function (region) {
                    return readCandidate(region).then(function (doubt) { outcome.competing += doubt ? 1 : 0; });
                });
            }).then(function () { return outcome; });
        };

        /** One region of a decoded photo; a fixed slice is never enlarged beyond the photo's own pixels. */
        var imageRegion = function (bitmap) {
            return function (region) {
                var scale = regionScale(region, bitmap.width, bitmap.height, 1);
                var picture = canvas(region.width * bitmap.width * scale, region.height * bitmap.height * scale);
                var context = picture.getContext('2d');
                context.imageSmoothingQuality = 'high';
                if (region.angle) {
                    place(context, picture, region, bitmap.width * scale, bitmap.height * scale);
                    context.drawImage(bitmap, 0, 0, bitmap.width * scale, bitmap.height * scale);
                } else {
                    context.drawImage(bitmap, region.left * bitmap.width, region.top * bitmap.height, region.width * bitmap.width,
                        region.height * bitmap.height, 0, 0, picture.width, picture.height);
                }
                return Promise.resolve(picture);
            };
        };

        var readImage = function (job, file, kind, bytes) {
            var size = imageSize(kind, bytes);
            if (!size) {
                throw new Outcome('damaged');
            }
            if (size.width * size.height > LIMITS.pixels) {
                throw new Outcome('pixels');
            }
            return job.own(win.createImageBitmap(file), function (bitmap) { bitmap.close(); }).then(function (bitmap) {
                var found = new Map();
                return readPage(job, found, { width: bitmap.width, height: bitmap.height }, imageRegion(bitmap)).then(function (page) {
                    return decide(found, page.refused, page.competing);
                });
            });
        };

        /** Visual text lines of one PDF page: items grouped by baseline, top to bottom, each line left to right. */
        var pageLines = function (content) {
            var rows = [];
            (content.items || []).forEach(function (item) {
                if (typeof item.str !== 'string' || item.str.trim() === '' || !item.transform) {
                    return;
                }
                var y = item.transform[5];
                var tolerance = Math.max(1, Math.abs(item.height || item.transform[3] || 0) / 2);
                var row = rows.find(function (candidate) { return Math.abs(candidate.y - y) <= tolerance; });
                if (!row) {
                    row = { y: y, items: [] };
                    rows.push(row);
                }
                row.items.push(item);
            });
            return rows.sort(function (a, b) { return b.y - a.y; }).map(function (row) {
                return row.items.sort(function (a, b) { return a.transform[4] - b.transform[4]; }).map(function (item) { return item.str; }).join('');
            });
        };

        /** Try text first on each page; a text match must not hide another passport on a scanned page. */
        var readPdf = function (job, bytes) {
            return job.guard(loadPdfjs()).then(function (library) {
                var task = library.getDocument({
                    data: bytes, wasmUrl: assets.pdfWasm, verbosity: 0, enableXfa: false, disableAutoFetch: true, disableStream: true,
                    disableRange: true, maxImageSize: LIMITS.pixels
                });
                job.cleanups.push(function () { return task.destroy(); });
                return job.guard(task.promise).catch(function (error) {
                    throw new Outcome(error && error.name === 'PasswordException' ? 'encrypted' : 'damaged');
                }).then(function (pdf) {
                    if (pdf.numPages > LIMITS.pages) {
                        throw new Outcome('pages');
                    }
                    var numbers = Array.from({ length: pdf.numPages }, function (unused, index) { return index + 1; });
                    var found = new Map();
                    var refused = 0;
                    var competing = 0;
                    var each = function (pages, work) {
                        return pages.reduce(function (chain, number) {
                            return chain.then(function () {
                                return job.guard(pdf.getPage(number)).then(function (page) { return work(page, number); });
                            });
                        }, Promise.resolve());
                    };
                    /**
                     * One region of one page, rendered directly at the resolution that region needs: the canvas is only the
                     * region's own size, and the full-page viewport is shifted so just that region lands on it. A full page
                     * is never rendered at a tight region's higher resolution, so no oversized canvas exists even
                     * momentarily.
                     */
                    var pageRegion = function (page, base) {
                        var draw = function (region, scale) {
                            var viewport = page.getViewport({ scale: scale });
                            var picture = canvas(region.width * viewport.width, region.height * viewport.height);
                            var context = picture.getContext('2d');
                            context.translate(-region.left * viewport.width, -region.top * viewport.height);
                            var render = page.render({ canvas: picture, canvasContext: context, viewport: viewport, annotationMode: library.AnnotationMode.DISABLE, background: '#ffffff' });
                            return job.guard(render.promise).then(function () { return picture; }, function (error) {
                                render.cancel();
                                release(picture);
                                throw error;
                            });
                        };
                        return function (region) {
                            var scale = regionScale(region, base.width, base.height, 4);
                            if (!region.line || region.directPdf) {
                                return draw(region, scale);
                            }
                            // PDF.js enlarges a scanned image without smoothing, which turns small letters into blocks, so a
                            // candidate is drawn at no more than the scale of the first, whole-page slice, then enlarged
                            // smoothly and turned level on a canvas, as a photo is.
                            var drawn = Math.min(scale, regionScale({ left: 0, top: 0, width: 1, height: 1 }, base.width, base.height, 4));
                            return draw(region, drawn).then(function (part) {
                                var picture = canvas(part.width * scale / drawn, part.height * scale / drawn);
                                var context = picture.getContext('2d');
                                context.imageSmoothingQuality = 'high';
                                place(context, picture, { left: 0, top: 0, width: 1, height: 1, angle: region.angle }, picture.width, picture.height);
                                context.drawImage(part, 0, 0, picture.width, picture.height);
                                release(part);
                                if (region.contrastPdf) {
                                    boostScanContrast(context, picture);
                                }
                                return picture;
                            });
                        };
                    };
                    var ocrPages = [];
                    return each(numbers, function (page, number) {
                        return job.guard(page.getTextContent()).then(function (content) {
                            var pageFound = new Map();
                            var unreadableZones = collect(pageLines(content), pageFound);
                            refused += unreadableZones;
                            // A PDF text layer can contain a second passport even when its check digits fail.
                            competing += unreadableZones;
                            if (!pageFound.size) {
                                ocrPages.push(number);
                            }
                            pageFound.forEach(function (value, key) { found.set(key, value); });
                        });
                    }).then(function () {
                        if (found.size > 1) {
                            return null;
                        }
                        return each(ocrPages, function (page) {
                            var pageFound = new Map();
                            var base = page.getViewport({ scale: 1 });
                            return readPage(job, pageFound, { width: base.width, height: base.height, retryCandidate: true }, pageRegion(page, base)).then(function (result) {
                                refused += result.refused;
                                competing += result.competing;
                                pageFound.forEach(function (value, key) { found.set(key, value); });
                            });
                        });
                    }).then(function () { return decide(found, refused, competing); });
                });
            });
        };

        return {
            /** Reads one file under a job; resolves to an outcome object, never rejects. */
            read: function (job, file) {
                if (!file || file.size === 0) {
                    return Promise.resolve({ status: 'unsupported' });
                }
                if (file.size > LIMITS.bytes) {
                    return Promise.resolve({ status: 'too_large' });
                }
                return job.guard(file.arrayBuffer()).then(function (buffer) {
                    var bytes = new Uint8Array(buffer);
                    var kind = sniff(bytes);
                    if (kind === null) {
                        throw new Outcome('unsupported');
                    }
                    return kind === 'pdf' ? readPdf(job, bytes) : readImage(job, file, kind, bytes);
                }).catch(function (error) {
                    if (job.cancelled) {
                        return { status: job.cancelled };
                    }
                    return { status: error instanceof Outcome ? error.status : 'damaged' };
                }).then(function (outcome) {
                    return job.finish().then(function () { return outcome; });
                });
            },
            loaders: { pdf: loadPdfjs, ocr: loadTesseract }
        };
    }

    /**
     * One reading's lifetime: cancel() or the runtime bound rejects every pending step and ends its workers. Loading failures
     * of the packaged libraries are marked unavailable so the panel can say the reader, not the file, failed.
     */
    function createJob(win, limitMs) {
        var job = { cancelled: null, cleanups: [], ocr: null };
        var listeners = [];
        var stop = function (reason) {
            if (job.cancelled) {
                return;
            }
            job.cancelled = reason;
            listeners.splice(0).forEach(function (reject) { reject(new Outcome(reason)); });
            job.finish();
        };
        var timer = win.setTimeout(function () { stop('timeout'); }, limitMs);
        job.guard = function (promise) {
            if (job.cancelled) {
                return Promise.reject(new Outcome(job.cancelled));
            }
            return new Promise(function (resolve, reject) {
                listeners.push(reject);
                Promise.resolve(promise).then(resolve, reject);
            });
        };
        /** A resource that must end with this reading: disposed at the end, or at once when it arrives after cancellation. */
        job.own = function (promise, dispose) {
            return job.guard(Promise.resolve(promise).then(function (value) {
                if (job.cancelled) {
                    dispose(value);
                    throw new Outcome(job.cancelled);
                }
                job.cleanups.push(function () { return dispose(value); });
                return value;
            }));
        };
        job.cancel = function () { stop('cancelled'); };
        job.finish = function () {
            win.clearTimeout(timer);
            var work = job.cleanups.splice(0).map(function (cleanup) {
                try {
                    return Promise.resolve(cleanup()).catch(function () {});
                } catch (ignored) {
                    return Promise.resolve();
                }
            });
            return Promise.all(work);
        };
        return job;
    }

    function format(template, values) {
        return String(template || '').replace(/:(\w+)/g, function (match, name) {
            return Object.prototype.hasOwnProperty.call(values, name) ? String(values[name]) : match;
        });
    }

    /** The browser features the reader needs; without any of them the panel is never shown. */
    function capable(win) {
        return typeof win.Worker === 'function' && typeof win.WebAssembly === 'object' && typeof win.createImageBitmap === 'function'
            && typeof win.Map === 'function' && typeof win.Promise === 'function' && typeof win.Blob === 'function'
            && typeof win.Blob.prototype.arrayBuffer === 'function';
    }

    function init(doc, win, engine) {
        var box = doc.querySelector('[data-passport-reader]');
        var travelers = doc.querySelector('[data-visa-request-travelers]');
        if (!box || !travelers || travelers.hidden || (!engine && !capable(win))) {
            return null;
        }
        var data = box.dataset;
        var messages = JSON.parse(data.messages || '{}');
        var reader = engine || createEngine(win, JSON.parse(data.assets || '{}'));
        var count = travelers.querySelector('[data-traveler-count]');
        var select = box.querySelector('[data-passport-reader-traveler]');
        var input = box.querySelector('[data-passport-reader-file]');
        var status = box.querySelector('[data-passport-reader-status]');
        var result = box.querySelector('[data-passport-reader-result]');
        var shown = box.querySelector('[data-passport-reader-number]');
        var current = box.querySelector('[data-passport-reader-current]');
        var note = box.querySelector('[data-passport-reader-note]');
        var apply = box.querySelector('[data-passport-reader-apply]');
        var dismiss = box.querySelector('[data-passport-reader-dismiss]');
        var field = function (traveler) { return doc.getElementById('request-passport-' + traveler); };
        var job = null;
        var suggestion = null;

        var say = function (text) { status.textContent = text || ''; };
        var traveler = function () { return Number(select.value) || 1; };
        var close = function () {
            suggestion = null;
            result.hidden = true;
            shown.textContent = '';
            current.textContent = '';
            note.textContent = '';
        };
        /** Stops any reading in progress; its late answer is then ignored. */
        var cancel = function () {
            if (job) {
                job.cancel();
                job = null;
            }
            input.disabled = false;
            box.removeAttribute('aria-busy');
        };
        var options = function () {
            var total = Math.max(1, Number(count.value) || 1);
            var keep = Math.min(traveler(), total);
            select.replaceChildren();
            for (var number = 1; number <= total; number++) {
                var option = doc.createElement('option');
                option.value = String(number);
                option.textContent = format(messages.traveler, { number: number });
                select.appendChild(option);
            }
            select.value = String(keep);
        };
        var render = function (outcome, number) {
            if (outcome.status !== 'found') {
                say(messages[outcome.status] || messages.damaged);
                return;
            }
            var target = field(number);
            if (!target || target.disabled) {
                say(messages.cancelled);
                return;
            }
            suggestion = { traveler: number, number: outcome.number, before: target.value };
            shown.textContent = outcome.number;
            current.textContent = target.value.trim() === '' ? messages.empty : target.value;
            var twin = Array.from({ length: Number(count.value) || 1 }, function (unused, index) { return index + 1; }).find(function (other) {
                var element = field(other);
                return other !== number && element && !element.disabled && element.value.replace(/\s+/g, '').toUpperCase() === outcome.number;
            });
            note.textContent = twin ? format(messages.duplicate, { number: twin }) : '';
            var same = target.value.replace(/\s+/g, '').toUpperCase() === outcome.number;
            apply.hidden = same;
            apply.textContent = target.value.trim() === '' ? messages.use : messages.replace;
            result.hidden = false;
            say(format(same ? messages.same : messages.found, { number: number }));
        };

        options();
        count.addEventListener('change', function () {
            // A traveler that is no longer visible can never receive a late or pending suggestion.
            if (traveler() > (Number(count.value) || 1)) {
                cancel();
                close();
                say('');
            }
            options();
        });
        select.addEventListener('change', function () {
            // A reading or suggestion belongs to the traveler chosen when the file was picked, never to the new choice.
            var reading = job !== null;
            if (reading || suggestion) {
                cancel();
                close();
                say(reading ? messages.cancelled : '');
            }
        });
        input.addEventListener('change', function () {
            cancel();
            close();
            var file = input.files && input.files[0];
            // The File reference is dropped from the control at once; the bytes live only in this reading.
            input.value = '';
            if (!file) {
                say('');
                return Promise.resolve('none');
            }
            var number = traveler();
            var mine = createJob(win, LIMITS.runtimeMs);
            job = mine;
            input.disabled = true;
            box.setAttribute('aria-busy', 'true');
            say(messages.reading);
            return reader.read(mine, file).then(function (outcome) {
                if (job !== mine) {
                    return 'stale';
                }
                job = null;
                input.disabled = false;
                box.removeAttribute('aria-busy');
                render(outcome, number);
                return outcome.status;
            });
        });
        apply.addEventListener('click', function () {
            var chosen = suggestion;
            var target = chosen ? field(chosen.traveler) : null;
            close();
            if (!chosen || !target || target.disabled || chosen.traveler > (Number(count.value) || 1)) {
                say(messages.cancelled);
                return;
            }
            // Typing after the preview wins: the suggestion never overwrites a value it did not show.
            if (target.value !== chosen.before) {
                say(format(messages.changed, { number: chosen.traveler }));
                return;
            }
            target.value = chosen.number;
            target.dispatchEvent(new win.Event('input', { bubbles: true }));
            target.dispatchEvent(new win.Event('change', { bubbles: true }));
            say(format(messages.applied, { number: chosen.traveler }));
            if (typeof target.focus === 'function') {
                target.focus();
            }
        });
        dismiss.addEventListener('click', function () {
            close();
            say('');
        });
        win.addEventListener('pagehide', cancel);
        box.hidden = false;

        return { suggestion: function () { return suggestion; }, busy: function () { return job !== null; } };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            LIMITS: LIMITS, SEARCH: SEARCH, checkDigit: checkDigit, td3: td3, collect: collect, zoneLike: zoneLike, segments: segments, candidates: candidates,
            regionScale: regionScale, decide: decide, sniff: sniff, imageSize: imageSize,
            createEngine: createEngine, createJob: createJob, capable: capable, format: format, init: init
        };
    } else if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { init(root.document, root); });
        } else {
            init(root.document, root);
        }
    }
}(typeof window !== 'undefined' ? window : globalThis));
