/**
 * S3 API personal settings.
 *
 * Loaded via Util::addScript(), so no inline <script> and therefore no CSP
 * nonce is required.
 */
(function () {
	'use strict';

	var APP = 's3_api';

	document.addEventListener('DOMContentLoaded', function () {
		var root = document.getElementById('s3api-settings');
		if (!root) {
			return;
		}

		var baseUrl = OC.generateUrl('/apps/s3_api/api/v1');

		function notify(message) {
			if (window.OC && OC.Notification && OC.Notification.showTemporary) {
				OC.Notification.showTemporary(message);
			} else {
				window.alert(message);
			}
		}

		function headers(extra) {
			var h = { requesttoken: OC.requestToken };
			if (extra) {
				Object.keys(extra).forEach(function (k) {
					h[k] = extra[k];
				});
			}
			return h;
		}

		/** Build an element with text content set safely (no HTML injection). */
		function el(tag, opts) {
			var node = document.createElement(tag);
			opts = opts || {};
			if (opts.text !== undefined) {
				node.textContent = opts.text;
			}
			if (opts.className) {
				node.className = opts.className;
			}
			if (opts.style) {
				node.setAttribute('style', opts.style);
			}
			if (opts.attrs) {
				Object.keys(opts.attrs).forEach(function (k) {
					node.setAttribute(k, opts.attrs[k]);
				});
			}
			(opts.children || []).forEach(function (c) {
				node.appendChild(c);
			});
			return node;
		}

		function loadBuckets() {
			fetch(baseUrl + '/buckets', { headers: headers() })
				.then(function (r) {
					return r.json();
				})
				.then(function (buckets) {
					var list = document.getElementById('s3api-bucket-list');
					list.textContent = '';

					if (!buckets.length) {
						list.appendChild(
							el('p', {
								children: [
									el('em', {
										text: t(APP, 'No buckets configured yet.'),
									}),
								],
							})
						);
						return;
					}

					buckets.forEach(function (bucket) {
						list.appendChild(renderBucket(bucket));
						loadKeys(bucket.id);
					});
				})
				.catch(function () {
					notify(t(APP, 'Failed to load buckets.'));
				});
		}

		function renderBucket(bucket) {
			var header = el('div', {
				style: 'display:flex; justify-content:space-between; align-items:center;',
				children: [
					el('div', {
						children: [
							el('strong', { text: bucket.bucketName }),
							document.createTextNode(' \u2192 '),
							el('code', { text: bucket.folderPath }),
						],
					}),
					el('button', {
						text: t(APP, 'Delete'),
						className: 's3api-delete-bucket error',
						attrs: { 'data-id': bucket.id },
					}),
				],
			});

			var keys = el('div', {
				className: 's3api-keys',
				style: 'margin-top:8px;',
				attrs: { 'data-bucket-id': bucket.id },
				children: [el('em', { text: t(APP, 'Loading keys\u2026') })],
			});

			var permission = el('select', {
				className: 's3api-key-permission',
				style: 'width:auto;',
				children: [
					el('option', {
						text: t(APP, 'Read Only'),
						attrs: { value: 'readonly' },
					}),
					el('option', {
						text: t(APP, 'Read/Write'),
						attrs: { value: 'readwrite' },
					}),
				],
			});

			var controls = el('div', {
				style: 'margin-top:8px;',
				children: [
					permission,
					el('input', {
						className: 's3api-key-label',
						style: 'width:150px;',
						attrs: {
							type: 'text',
							placeholder: t(APP, 'Label (optional)'),
						},
					}),
					el('button', {
						text: t(APP, 'Create API Key'),
						className: 's3api-add-key',
						attrs: { 'data-bucket-id': bucket.id },
					}),
				],
			});

			return el('div', {
				className: 's3api-bucket',
				style:
					'border:1px solid var(--color-border, #ccc); border-radius:8px; padding:12px; margin:8px 0;',
				attrs: { 'data-id': bucket.id },
				children: [header, renderCors(bucket), keys, controls],
			});
		}

		// ---- cors ------------------------------------------------------

		// As the server checks it: any scheme (tauri://, capacitor:// too),
		// host and port, nothing after.
		// ASCII only: browsers send IDN hosts as punycode.
		var ORIGIN_RE = /^[A-Za-z][A-Za-z0-9+.-]*:\/\/[^\/?#@\\\u0000-\u0020\u007f-\uffff]+$/;

		/**
		 * For a `*` that reaches beyond one domain, a host it also lets in;
		 * null when it is harmless: `https://*.example.de` (subdomains) or a
		 * wildcard port (`https://host:*`).
		 */
		function openPatternExample(origin) {
			var star = origin.indexOf('*');
			var scheme = origin.indexOf('://');
			if (origin === '*' || star === -1 || scheme === -1) {
				return null;
			}
			var hostStart = scheme + 3;
			if (origin.charAt(star - 1) === ':' && star - 1 > hostStart) {
				return null;
			}
			if (star === hostStart && origin.charAt(star + 1) === '.') {
				return null;
			}
			// `app.example.de*` -> `app.example.de.evil.example`,
			// `*example.de` -> `evilexample.de`.
			var atHostEnd = star === origin.length - 1 || origin.charAt(star + 1) === ':';
			return origin.replace('*', atHostEnd ? '.evil.example' : 'evil');
		}

		/**
		 * Run `action` once the password is confirmed. Core's dialog asks
		 * only when the last confirmation is older than half an hour.
		 */
		function withPasswordConfirmation(action) {
			if (window.OC && OC.PasswordConfirmation && typeof OC.PasswordConfirmation.requirePasswordConfirmation === 'function') {
				OC.PasswordConfirmation.requirePasswordConfirmation(action, {}, function () {
					notify(t(APP, 'Password confirmation is required.'));
				});
			} else {
				action();
			}
		}

		/** OC.dialogs.confirm where there is one, the browser's otherwise. */
		function confirmThen(message, onYes) {
			if (window.OC && OC.dialogs && typeof OC.dialogs.confirm === 'function') {
				OC.dialogs.confirm(message, t(APP, 'S3 API'), function (yes) {
					if (yes) {
						onYes();
					}
				}, true);
			} else if (window.confirm(message)) {
				onYes();
			}
		}

		function parseOrigins(text) {
			return text
				.split('\n')
				.map(function (line) {
					return line.trim();
				})
				.filter(function (line) {
					return line !== '';
				});
		}

		function saveCors(bucketId, payload) {
			return fetch(baseUrl + '/buckets/' + bucketId + '/cors', {
				method: 'PUT',
				headers: headers({ 'Content-Type': 'application/json' }),
				body: JSON.stringify(payload),
			})
				.then(function (r) {
					return r.json().then(function (d) {
						return { ok: r.ok, data: d };
					});
				})
				.then(function (res) {
					if (!res.ok) {
						notify((res.data && res.data.error) || t(APP, 'Failed to save the CORS settings.'));
						return null;
					}
					return res.data;
				})
				.catch(function () {
					notify(t(APP, 'Failed to save the CORS settings.'));
					return null;
				});
		}

		/**
		 * The CORS block of a bucket. Re-rendered in place from the bucket
		 * the API returns after every change.
		 */
		function renderCors(bucket) {
			var wrap = el('div', { className: 's3api-cors', style: 'margin-top:8px;' });
			fillCors(wrap, bucket);
			return wrap;
		}

		function fillCors(wrap, bucket) {
			wrap.textContent = '';
			var cors = bucket.cors || { enabled: false, rules: null, origins: [] };
			var simple = cors.origins !== null;
			var checkboxId = 's3api-cors-' + bucket.id;

			var checkbox = el('input', {
				className: 'checkbox',
				attrs: { type: 'checkbox', id: checkboxId },
			});
			checkbox.checked = !!cors.enabled;

			wrap.appendChild(
				el('div', {
					children: [
						checkbox,
						el('label', { text: t(APP, 'Enable CORS'), attrs: { for: checkboxId } }),
					],
				})
			);

			var textarea = el('textarea', {
				style: 'width:100%; max-width:500px; min-height:4em; font-family:monospace;',
				attrs: {
					rows: '3',
					placeholder: 'https://cloud.example.com',
					'aria-label': t(APP, 'Allowed origins (one per line)'),
				},
			});
			textarea.value = simple ? cors.origins.join('\n') : '';

			function currentOrigins() {
				return parseOrigins(textarea.value);
			}

			function apply(data) {
				if (data) {
					fillCors(wrap, data);
				}
			}

			// Only the switch: the rules stay as stored, whatever unsaved text
			// is in the box -- which must neither block switching off nor be
			// saved along with it.
			checkbox.addEventListener('change', function () {
				saveCors(bucket.id, { enabled: checkbox.checked }).then(function (data) {
					if (data) {
						apply(data);
					} else {
						checkbox.checked = !checkbox.checked;
					}
				});
			});

			if (!cors.enabled) {
				return;
			}

			var details = el('div', { style: 'margin:6px 0 0 4px;' });
			details.appendChild(el('label', { text: t(APP, 'Allowed origins (one per line)') }));
			details.appendChild(el('br'));

			if (simple) {
				details.appendChild(textarea);
				var save = el('button', { text: t(APP, 'Save') });
				save.addEventListener('click', function () {
					var origins = currentOrigins();
					var bad = origins.filter(function (o) {
						return o !== '*' && (!ORIGIN_RE.test(o) || o.split('*').length > 2);
					});
					if (bad.length) {
						notify(t(APP, 'Not an origin (scheme://host[:port], at most one *): {origin}', { origin: bad[0] }));
						return;
					}
					saveCors(bucket.id, { enabled: true, origins: origins }).then(apply);
				});
				details.appendChild(el('div', { children: [save] }));
				if (!origins(cors).length) {
					details.appendChild(
						el('p', {
							text: t(APP, 'No origins yet: browsers are not let in until there is one.'),
							style: 'color:var(--color-text-maxcontrast, #767676);',
						})
					);
				}
			} else {
				textarea.value = (cors.rules || [])
					.map(function (rule) {
						return (rule.allowedOrigins || []).join('\n');
					})
					.join('\n');
				textarea.readOnly = true;
				details.appendChild(textarea);
				details.appendChild(
					el('p', {
						text: n(APP, 'The rules were set through the S3 API (%n rule).', 'The rules were set through the S3 API (%n rules).', (cors.rules || []).length),
					})
				);
				var replace = el('button', { text: t(APP, 'Replace with a simple origin list') });
				replace.addEventListener('click', function () {
					confirmThen(t(APP, 'Replace the rules set through the S3 API with one rule for these origins? It allows all methods (GET, PUT, POST, DELETE, HEAD) and all request headers, whatever the current rules restrict.'), function () {
						saveCors(bucket.id, { enabled: true, origins: parseOrigins(textarea.value) }).then(apply);
					});
				});
				details.appendChild(el('div', { children: [replace] }));
			}

			var open = origins(cors).filter(function (o) {
				return openPatternExample(o) !== null;
			});
			if (open.length) {
				details.appendChild(
					el('p', {
						text: t(APP, 'Warning: {origin} also matches hosts outside your domain, such as {example}.', {
							origin: open[0],
							example: openPatternExample(open[0]),
						}),
						style: 'color:var(--color-warning-text, #8a6d00); background:var(--color-warning, #fff3cd); padding:4px 8px; border-radius:4px;',
					})
				);
			}

			if (origins(cors).indexOf('*') !== -1) {
				details.appendChild(
					el('p', {
						text: t(APP, 'Warning: * lets a page from any website read the answers of this bucket, given a key.'),
						style: 'color:var(--color-warning-text, #8a6d00); background:var(--color-warning, #fff3cd); padding:4px 8px; border-radius:4px;',
					})
				);
			}

			details.appendChild(
				el('p', {
					text: t(APP, 'CORS lets browser apps from these origins read the answers of this bucket. Access still requires an API key.'),
					style: 'font-size:0.9em; color:var(--color-text-maxcontrast, #767676);',
				})
			);
			wrap.appendChild(details);
		}

		/** Every origin of every rule. */
		function origins(cors) {
			var all = [];
			(cors.rules || []).forEach(function (rule) {
				(rule.allowedOrigins || []).forEach(function (o) {
					all.push(o);
				});
			});
			return all;
		}

		function loadKeys(bucketId) {
			fetch(baseUrl + '/buckets/' + bucketId + '/keys', { headers: headers() })
				.then(function (r) {
					return r.json();
				})
				.then(function (keys) {
					var container = document.querySelector(
						'.s3api-keys[data-bucket-id="' + bucketId + '"]'
					);
					if (!container) {
						return;
					}
					container.textContent = '';

					if (!keys.length) {
						container.appendChild(
							el('em', {
								text: t(APP, 'No API keys yet.'),
								style: 'color:var(--color-text-lighter, #999);',
							})
						);
						return;
					}

					var headRow = el('tr', {
						children: [
							t(APP, 'Access Key'),
							t(APP, 'Permission'),
							t(APP, 'Label'),
							t(APP, 'Created'),
							'',
						].map(function (label) {
							return el('th', { text: label });
						}),
					});

					var body = el(
						'tbody',
						{
							children: keys.map(function (key) {
								return el('tr', {
									children: [
										el('td', {
											children: [el('code', { text: key.accessKey })],
										}),
										el('td', { text: key.permission }),
										el('td', { text: key.label || '' }),
										el('td', {
											text: key.createdAt
												? key.createdAt.substring(0, 10)
												: '',
										}),
										el('td', {
											children: [
												el('button', {
													text: t(APP, 'Delete'),
													className: 's3api-delete-key error',
													attrs: {
														'data-bucket-id': bucketId,
														'data-key-id': key.id,
													},
												}),
											],
										}),
									],
								});
							}),
						}
					);

					container.appendChild(
						el('table', {
							style: 'width:100%; font-size:0.9em;',
							children: [el('thead', { children: [headRow] }), body],
						})
					);
				})
				.catch(function () {
					notify(t(APP, 'Failed to load API keys.'));
				});
		}

		// ---- folder picker ----------------------------------------------

		// OC.dialogs.filepicker is core's legacy wrapper around the Vue file
		// picker, shipped on every page (33-36); using @nextcloud/dialogs
		// directly would need a build step this app does not have. With the
		// directory mimetype it lists only folders and allows picking them;
		// with nothing selected, "Choose" takes the folder you navigated
		// into. The callback gets the path relative to the user's files
		// root, e.g. /Documents/shared.
		//
		// The home itself comes back as "/". Clicking Choose right away
		// lands there, and a bucket on the whole home would block every
		// other one, so that is left to typing "/" deliberately.
		document
			.getElementById('s3api-choose-folder')
			.addEventListener('click', function () {
				if (!window.OC || !OC.dialogs || typeof OC.dialogs.filepicker !== 'function') {
					notify(t(APP, 'The folder picker is not available, please type the path.'));
					return;
				}
				OC.dialogs.filepicker(
					t(APP, 'Choose a folder'),
					function (path) {
						if (!path) {
							return;
						}
						if (path === '/') {
							notify(t(APP, 'That is your whole home folder. Open a folder and choose it, or type / to really register the whole home.'));
							return;
						}
						document.getElementById('s3api-folder-path').value = path;
					},
					false,
					'httpd/unix-directory',
					true,
					OC.dialogs.FILEPICKER_TYPE_CHOOSE
				);
			});

		// ---- add bucket ------------------------------------------------

		document
			.getElementById('s3api-add-bucket-btn')
			.addEventListener('click', function () {
				var folderPath = document
					.getElementById('s3api-folder-path')
					.value.trim();
				var bucketName = document
					.getElementById('s3api-bucket-name')
					.value.trim();

				if (!folderPath || !bucketName) {
					notify(t(APP, 'Please fill in both folder path and bucket name.'));
					return;
				}

				fetch(baseUrl + '/buckets', {
					method: 'POST',
					headers: headers({ 'Content-Type': 'application/json' }),
					body: JSON.stringify({
						folderPath: folderPath,
						bucketName: bucketName,
					}),
				})
					.then(function (r) {
						return r.json().then(function (d) {
							return { ok: r.ok, data: d };
						});
					})
					.then(function (res) {
						if (res.ok) {
							document.getElementById('s3api-folder-path').value = '';
							document.getElementById('s3api-bucket-name').value = '';
							loadBuckets();
						} else {
							notify(
								(res.data && res.data.error) ||
									t(APP, 'Failed to create bucket.')
							);
						}
					})
					.catch(function () {
						notify(t(APP, 'Failed to create bucket.'));
					});
			});

		// ---- delegated handlers ----------------------------------------

		root.addEventListener('click', function (e) {
			var target = e.target;

			if (target.classList.contains('s3api-delete-bucket')) {
				var bucketId = target.getAttribute('data-id');
				if (!window.confirm(t(APP, 'Delete this bucket and all its API keys?'))) {
					return;
				}
				fetch(baseUrl + '/buckets/' + bucketId, {
					method: 'DELETE',
					headers: headers(),
				}).then(loadBuckets);
				return;
			}

			if (target.classList.contains('s3api-add-key')) {
				var addBucketId = target.getAttribute('data-bucket-id');
				var container = target.parentElement;
				var permission = container.querySelector(
					'.s3api-key-permission'
				).value;
				var labelInput = container.querySelector('.s3api-key-label');

				// A key outlives the session: the server wants the password
				// confirmed in the last half hour, as for app passwords.
				withPasswordConfirmation(function () {
					fetch(baseUrl + '/buckets/' + addBucketId + '/keys', {
						method: 'POST',
						headers: headers({ 'Content-Type': 'application/json' }),
						body: JSON.stringify({
							permission: permission,
							label: labelInput.value.trim(),
						}),
					})
						.then(function (r) {
							return r.json().then(function (d) {
								return { ok: r.ok, data: d };
							});
						})
						.then(function (res) {
							if (res.ok) {
								document.getElementById('s3api-modal-access-key').value =
									res.data.accessKey;
								document.getElementById('s3api-modal-secret-key').value =
									res.data.secretKey;
								document.getElementById('s3api-secret-modal').style.display =
									'flex';
								labelInput.value = '';
								loadKeys(addBucketId);
							} else {
								notify(
									(res.data && res.data.error) || t(APP, 'Failed to create key.')
								);
							}
						})
						.catch(function () {
							notify(t(APP, 'Failed to create key.'));
						});
				});
				return;
			}

			if (target.classList.contains('s3api-delete-key')) {
				var keyBucketId = target.getAttribute('data-bucket-id');
				var keyId = target.getAttribute('data-key-id');
				if (!window.confirm(t(APP, 'Delete this API key?'))) {
					return;
				}
				fetch(baseUrl + '/buckets/' + keyBucketId + '/keys/' + keyId, {
					method: 'DELETE',
					headers: headers(),
				}).then(function () {
					loadKeys(keyBucketId);
				});
			}
		});

		// The secret is shown once. Clear it from the DOM when the dialog
		// closes, and when the page is left, so neither a later look at the
		// page nor the back/forward cache brings it back.
		function clearSecret() {
			document.getElementById('s3api-modal-access-key').value = '';
			document.getElementById('s3api-modal-secret-key').value = '';
			document.getElementById('s3api-secret-modal').style.display = 'none';
		}

		document
			.getElementById('s3api-modal-close')
			.addEventListener('click', clearSecret);
		window.addEventListener('pagehide', clearSecret);

		loadBuckets();
	});
})();
