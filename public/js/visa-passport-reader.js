/*
 * VISA-PASSPORT-READER: optional on-device reading of one traveler's passport number on the new Visa request form.
 * The chosen JPEG/PNG photo or PDF is read in this browser only, with the self-hosted PDF.js and Tesseract.js files named in
 * the panel's data-assets: nothing is uploaded, stored, cached or attached, and the file control has no name, so the request
 * form never posts it. A number is offered only when exactly one standard two-line TD3 machine zone passes all of its check
 * digits and structure; it is written only into the chosen traveler's existing field, and only when the employee applies it.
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

    /**
     * Adds every verified pair among consecutive non-empty lines to the found map (keyed by the whole verified line 2, so the
     * same zone read twice counts once) and returns how many machine-zone-shaped pairs failed verification.
     */
    function collect(lines, found) {
        var clean = (Array.isArray(lines) ? lines : []).map(function (line) {
            return String(line).toUpperCase().replace(/\s+/g, '');
        }).filter(function (line) { return line !== ''; });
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
            }
        }
        return refused;
    }

    /** Exactly one verified zone is a suggestion; none or several is never one. */
    function decide(found, refused) {
        var numbers = Array.from(found.values());
        if (numbers.length === 1) {
            return { status: 'found', number: numbers[0] };
        }
        return { status: numbers.length > 1 ? 'many' : (refused > 0 ? 'unverified' : 'none') };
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

        /** Recognizes MRZ characters only; `mode` is a Tesseract page segmentation mode, or null for its default. */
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
                    .then(function () { return worker.recognize(picture); });
            })).then(function (result) {
                return String(result && result.data && result.data.text || '').split(/\r\n|\r|\n/);
            });
        };

        /**
         * Runs the shared crop tiers against one page image, mutating `found` and returning how many machine-zone-shaped
         * pairs across every tried tier failed verification. Stops at the first tier that reads any such pair.
         */
        var tieredRecognize = function (job, found, renderTier) {
            var refused = 0;
            return CROP_TIERS.reduce(function (chain, tier) {
                return chain.then(function () {
                    if (found.size > 0) {
                        return null;
                    }
                    return renderTier(tier).then(function (picture) {
                        return recognize(job, picture, tier.mode).then(function (lines) {
                            release(picture);
                            refused += collect(lines, found);
                        });
                    });
                });
            }, Promise.resolve()).then(function () { return refused; });
        };

        /** The lower slice of a decoded photo at the given tier, scaled up to the pixel bound for that slice alone. */
        var imageTier = function (bitmap) {
            return function (tier) {
                var height = bitmap.height * (1 - tier.top);
                var scale = Math.min(1, LIMITS.edge / Math.max(bitmap.width, height));
                var picture = canvas(bitmap.width * scale, height * scale);
                picture.getContext('2d').drawImage(bitmap, 0, bitmap.height * tier.top, bitmap.width, height, 0, 0, picture.width, picture.height);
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
                return tieredRecognize(job, found, imageTier(bitmap)).then(function (refused) { return decide(found, refused); });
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
                    var each = function (pages, work) {
                        return pages.reduce(function (chain, number) {
                            return chain.then(function () {
                                return job.guard(pdf.getPage(number)).then(function (page) { return work(page, number); });
                            });
                        }, Promise.resolve());
                    };
                    /**
                     * One tier of one page, rendered directly at the resolution that tier needs: the canvas is only the
                     * cropped slice's own size, and the full-page viewport is shifted up so just that lower slice lands on
                     * it. A full page is never rendered at a tight tier's higher resolution, so no oversized canvas exists
                     * even momentarily.
                     */
                    var pageTier = function (page) {
                        return function (tier) {
                            var base = page.getViewport({ scale: 1 });
                            var height = base.height * (1 - tier.top);
                            var scale = Math.min(4, LIMITS.edge / Math.max(base.width, height));
                            var viewport = page.getViewport({ scale: scale });
                            var picture = canvas(viewport.width, height * scale);
                            var context = picture.getContext('2d');
                            context.translate(0, -(viewport.height - picture.height));
                            var render = page.render({ canvas: picture, canvasContext: context, viewport: viewport, annotationMode: library.AnnotationMode.DISABLE, background: '#ffffff' });
                            return job.guard(render.promise).then(function () { return picture; }, function (error) {
                                render.cancel();
                                release(picture);
                                throw error;
                            });
                        };
                    };
                    var ocrPages = [];
                    return each(numbers, function (page, number) {
                        return job.guard(page.getTextContent()).then(function (content) {
                            var pageFound = new Map();
                            refused += collect(pageLines(content), pageFound);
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
                            return tieredRecognize(job, pageFound, pageTier(page)).then(function (pageRefused) {
                                refused += pageRefused;
                                pageFound.forEach(function (value, key) { found.set(key, value); });
                            });
                        });
                    }).then(function () { return decide(found, refused); });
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
            LIMITS: LIMITS, checkDigit: checkDigit, td3: td3, collect: collect, decide: decide, sniff: sniff, imageSize: imageSize,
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
