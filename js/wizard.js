/**
 * Queryra Setup Wizard JavaScript
 */

jQuery(document).ready(function($) {

    // Escape a value before concatenating it into HTML. Record names and
    // API error messages pass through the Queryra API but originate from
    // post titles (which authors without unfiltered_html can seed with
    // markup) — injecting them raw into admin pages is a stored-XSS sink.
    function escapeHtml(value) {
        return $('<div>').text(String(value)).html();
    }

    // Step 1: Connection mode toggle
    $('input[name="connection_mode"]').on('change', function() {
        if ($(this).val() === 'existing') {
            $('#queryra-existing-form').show();
            $('#queryra-new-form').hide();
        } else {
            $('#queryra-existing-form').hide();
            $('#queryra-new-form').show();
        }
    });

    // Step 1: Save API key (existing account)
    $('#queryra-save-api-key').on('click', function() {
        saveApiKey($(this), '#queryra-api-key');
    });

    // Step 1: Save API key (new account)
    $('#queryra-save-new-key').on('click', function() {
        saveApiKey($(this), '#queryra-api-key-new');
    });

    // Common function to save API key
    function saveApiKey($button, inputSelector) {
        var apiKey = $(inputSelector).val().trim();

        if (!apiKey) {
            showStatus('error', 'Please enter your API key');
            return;
        }

        $button.prop('disabled', true).text('Checking...');

        // Save to WordPress options
        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_wizard_save_api_key',
                nonce: queryraWizard.nonce,
                api_key: apiKey
            },
            success: function(response) {
                if (response.success) {
                    // Redirect to step 2
                    window.location.href = '?page=queryra-setup-wizard&step=2';
                } else {
                    showStatus('error', response.data.message);
                    $button.prop('disabled', false).html('Continue <span class="dashicons dashicons-arrow-right-alt2"></span>');
                }
            },
            error: function() {
                showStatus('error', 'Connection failed. Please try again.');
                $button.prop('disabled', false).html('Continue <span class="dashicons dashicons-arrow-right-alt2"></span>');
            }
        });
    }

    // Step 2: Post-type checkboxes — dynamic summary + Start button gating
    function updateImportSummary() {
        var $container = $('#queryra-import-types');
        if (!$container.length) return;

        var limit = parseInt($container.data('limit'), 10) || 0;
        var total = 0;
        var selectedCount = 0;

        $('.queryra-type-checkbox').each(function() {
            if ($(this).is(':checked') && !$(this).is(':disabled')) {
                total += parseInt($(this).data('count'), 10) || 0;
                selectedCount++;
            }
        });

        $('#queryra-summary-within-limit, #queryra-summary-over-limit, #queryra-summary-none').hide();

        var $startBtn = $('#queryra-start-import');

        if (selectedCount === 0) {
            $('#queryra-summary-none').show();
            $startBtn.prop('disabled', true);
        } else if (limit > 0 && total > limit) {
            $('#queryra-selected-total').text(total.toLocaleString());
            $('#queryra-summary-over-limit').show();
            $startBtn.prop('disabled', false);
        } else {
            $('#queryra-will-import-count').text(total.toLocaleString());
            $('#queryra-summary-within-limit').show();
            $startBtn.prop('disabled', false);
        }
    }

    $('.queryra-type-checkbox').on('change', updateImportSummary);
    updateImportSummary();

    // Step 2: Start Import (batched)
    $('#queryra-start-import').on('click', function() {
        var $button = $(this);

        // Defensive: jQuery's :checked also matches disabled controls, so a
        // disabled box would be submitted even though the user cannot act on
        // it. Nothing disables these today (empty types are simply unticked
        // and remain selectable), and the summary above applies the same rule.
        var selectedTypes = $('.queryra-type-checkbox:checked').not(':disabled').map(function() {
            return $(this).val();
        }).get();

        if (selectedTypes.length === 0) {
            alert('Please select at least one content type to import.');
            return;
        }

        $button.prop('disabled', true).text('Saving selection...');

        // Show progress bar
        $('#queryra-import-progress').show();
        $('#queryra-import-success').hide();

        // Phase 0: Save selected post types so sync endpoints use them
        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_wizard_save_post_types',
                nonce: queryraWizard.nonce,
                post_types: selectedTypes
            },
            success: function(saveResp) {
                if (!saveResp.success) {
                    alert('Error: ' + saveResp.data.message);
                    resetImportButton($button);
                    return;
                }
                fetchSyncInfoAndImport($button);
            },
            error: function() {
                alert('Failed to save content type selection. Please try again.');
                resetImportButton($button);
            }
        });
    });

    function fetchSyncInfoAndImport($button) {
        $button.text('Checking plan...');

        // Phase 1: Get sync info (plan limits, batch size)
        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_get_sync_info',
                nonce: queryraWizard.syncNonce
            },
            success: function(response) {
                if (!response.success) {
                    alert('Error: ' + response.data.message);
                    resetImportButton($button);
                    return;
                }

                var info = response.data;

                // Plan is full
                if (info.record_limit > 0 && info.current_records >= info.record_limit) {
                    alert('Plan limit reached (' + info.current_records + '/' + info.record_limit + ' records). Please upgrade your plan or delete existing records.');
                    resetImportButton($button);
                    return;
                }

                // No posts
                if (info.will_sync === 0) {
                    alert('No published content found to import.');
                    resetImportButton($button);
                    return;
                }

                // Phase 2: Batched import
                startWizardBatchSync($button, info);
            },
            error: function() {
                alert('Failed to check plan limits. Please try again.');
                resetImportButton($button);
            }
        });
    }

    function startWizardBatchSync($button, info) {
        var offset = 0;
        var totalSynced = 0;
        var willSync = info.will_sync;
        var batchSize = info.batch_size;

        $button.text('Importing...');
        $('#queryra-import-status').text('Importing content... Please keep this tab open.');
        $('#queryra-import-info').text('0 / ' + willSync + ' records');
        $('#queryra-import-progress-bar').css('width', '0%').text('');

        function sendBatch() {
            if (totalSynced >= willSync) {
                onImportDone();
                return;
            }

            var currentBatch = Math.min(batchSize, willSync - totalSynced);

            $.ajax({
                url: queryraWizard.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'queryra_sync_batch',
                    nonce: queryraWizard.syncNonce,
                    offset: offset,
                    batch_size: currentBatch
                },
                success: function(resp) {
                    if (!resp.success) {
                        onImportError('Batch error: ' + resp.data.message);
                        return;
                    }

                    var synced = resp.data.synced;

                    if (synced === 0) {
                        onImportDone();
                        return;
                    }

                    totalSynced += synced;
                    offset += synced;

                    var percent = Math.min(Math.round((totalSynced / willSync) * 100), 100);
                    $('#queryra-import-progress-bar').css('width', percent + '%').text(percent + '%');
                    $('#queryra-import-info').text(totalSynced + ' / ' + willSync + ' records');

                    sendBatch();
                },
                error: function(xhr, textStatus) {
                    // Build a meaningful message for the user. The default
                    // "try again" is useless when the same condition (timeout,
                    // payload too big, hosting limit) will reproduce on retry.
                    var httpStatus = xhr && xhr.status ? xhr.status : 0;
                    var responseExcerpt = xhr && xhr.responseText
                        ? String(xhr.responseText).substring(0, 300)
                        : '';
                    var userMessage = 'Import batch failed';

                    if (httpStatus === 0) {
                        userMessage += ' — the request was interrupted (likely a timeout or hosting limit). Try uploading Posts + Pages first, then Products separately from Settings.';
                    } else if (httpStatus === 413) {
                        userMessage += ' (HTTP 413 — payload too large). Try splitting the import: send Posts + Pages first, Products later, from Settings.';
                    } else if (httpStatus === 504 || httpStatus === 502 || httpStatus === 503) {
                        userMessage += ' (HTTP ' + httpStatus + ' — server timeout). Try splitting Posts/Pages from Products in Settings, or retry in a few minutes.';
                    } else if (httpStatus === 500) {
                        userMessage += ' (HTTP 500 — server error). Check wp-content/debug.log on your site for details, then contact support.';
                    } else {
                        userMessage += ' (HTTP ' + httpStatus + ' / ' + textStatus + '). Please try again, or contact support if it repeats.';
                    }

                    // Fire-and-forget telemetry so we see the failure pattern
                    // server-side without asking the customer for debug logs.
                    // Honours QUERYRA_DISABLE_ANALYTICS — the server-side
                    // handler will no-op when analytics is disabled.
                    try {
                        $.ajax({
                            url: queryraWizard.ajaxUrl,
                            type: 'POST',
                            data: {
                                action: 'queryra_report_client_error',
                                nonce: queryraWizard.syncNonce,
                                context: 'wizard_import',
                                http_status: httpStatus,
                                error_text: responseExcerpt,
                                batch_offset: offset,
                                batch_size: currentBatch
                            }
                        });
                    } catch (e) { /* never let telemetry break the UX */ }

                    onImportError(userMessage);
                }
            });
        }

        function onImportDone() {
            $('#queryra-import-progress-bar').css('width', '100%').text('100%');
            $('#queryra-import-info').text(totalSynced + ' / ' + totalSynced + ' records');

            // Mark import as done
            $.ajax({
                url: queryraWizard.ajaxUrl,
                type: 'POST',
                data: {
                    action: 'queryra_wizard_mark_import_done',
                    nonce: queryraWizard.syncNonce
                }
            });

            setTimeout(function() {
                $('#queryra-import-progress').hide();
                $('#queryra-import-success').show();
                $('#queryra-success-message').text('Successfully imported ' + totalSynced + ' records to Queryra');
                $('#queryra-continue-step3').prop('disabled', false);
                $button.hide();
            }, 500);
        }

        function onImportError(msg) {
            alert(msg + '\n\nAlready imported records are safe. You can retry.');
            $button.prop('disabled', false).html('<span class="dashicons dashicons-upload"></span> Retry Import');
        }

        sendBatch();
    }

    function resetImportButton($button) {
        $button.prop('disabled', false).html('<span class="dashicons dashicons-upload"></span> Start Import Now');
        $('#queryra-import-progress').hide();
    }

    // Step 2: Continue to Step 3
    $('#queryra-continue-step3').on('click', function() {
        window.location.href = '?page=queryra-setup-wizard&step=3';
    });

    // Step 3: Check Status
    $('#queryra-check-status').on('click', function() {
        var $button = $(this);
        var originalText = $button.html();

        // Disable button and show checking
        $button.prop('disabled', true).html('<span class="dashicons dashicons-update" style="animation: rotation 2s infinite linear;"></span> Checking...');

        // Check status
        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_wizard_check_status',
                nonce: queryraWizard.nonce
            },
            success: function(response) {
                if (response.success) {
                    var data = response.data;

                    // Update stats
                    $('#queryra-total-records').text(data.records_count.toLocaleString());
                    $('#queryra-pending-sync-number span').text(data.unsynced_count.toLocaleString());

                    // Update color based on status
                    if (data.is_synced) {
                        $('#queryra-pending-sync-number span').css('color', '#00a32a');
                        $('#queryra-sync-instructions').hide();
                        $('#queryra-sync-complete').show();
                        $('#queryra-continue-step4').prop('disabled', false);
                    } else {
                        $('#queryra-pending-sync-number span').css('color', '#d63638');
                        $('#queryra-sync-instructions').show();
                        $('#queryra-sync-complete').hide();
                        $('#queryra-continue-step4').prop('disabled', true);
                    }

                    // Re-enable button
                    $button.prop('disabled', false).html(originalText);
                } else {
                    alert('Error: ' + response.data.message);
                    $button.prop('disabled', false).html(originalText);
                }
            },
            error: function() {
                alert('Failed to check status. Please try again.');
                $button.prop('disabled', false).html(originalText);
            }
        });
    });

    // Step 3: Continue to Step 4
    $('#queryra-continue-step4').on('click', function() {
        window.location.href = '?page=queryra-setup-wizard&step=4';
    });

    // Step 4: Turn on AI search.
    //
    // The step used to end on "Setup Complete! AI-powered search is ready to
    // use." whatever the switch said, which on a clean install was every time.
    // This is the click that makes that sentence true, and it is the only thing
    // in the wizard that writes the switch. The box is replaced in place rather
    // than reloading the step, so the test search below keeps whatever the owner
    // was doing with it.
    $('#queryra-enable-ai').on('click', function() {
        var $button = $(this);
        var $box = $('#queryra-enable-ai-box');
        var texts = (queryraWizard && queryraWizard.aiOn) ? queryraWizard.aiOn : {};

        $button.prop('disabled', true).html('<span class="dashicons dashicons-update" style="animation: rotation 2s infinite linear;"></span> ' + escapeHtml(texts.working || 'Turning it on...'));

        // Both sentences carry a %s where the word "Settings" goes, so the link
        // lands inside the sentence in any language rather than being bolted on
        // after the full stop. Escape first, then substitute: escapeHtml leaves
        // the placeholder alone, so the anchor is the only markup that survives.
        function withLink(sentence, fallback) {
            var link = '<a href="' + escapeHtml(texts.settingsUrl || '') + '">'
                + escapeHtml(texts.settingsText || 'Settings') + '</a>';
            var text = escapeHtml(sentence || fallback);

            return text.indexOf('%s') === -1 ? text : text.replace('%s', link);
        }

        function settled(ok, sentence, fallback) {
            if (ok) {
                $box.css({ background: '#e7f7ed', borderLeftColor: '#00a32a' }).html(
                    '<h4 style="margin: 0; font-size: 15px; color: #00a32a;">' +
                    '<span class="dashicons dashicons-yes-alt" style="font-size: 20px; width: 20px; height: 20px;"></span> ' +
                    withLink(sentence, fallback) + '</h4>'
                );
                return;
            }

            // Still blue, not red: nothing broke on the site, the one thing that
            // did not happen is this write, and the sentence says where to go.
            $box.html(
                '<h4 style="margin: 0; font-size: 15px; color: #2271b1;">' +
                '<span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px;"></span> ' +
                withLink(sentence, fallback) + '</h4>'
            );
        }

        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_wizard_enable_ai_search',
                nonce: queryraWizard.nonce
            },
            success: function(response) {
                if (response && response.success) {
                    settled(true, texts.done, 'Setup complete. AI search is on for your visitors. You can turn it off any time in %s.');
                } else {
                    var msg = (response && response.data && response.data.message)
                        ? response.data.message
                        : texts.failed;
                    settled(false, msg, "Couldn't turn it on here. Turn it on in %s.");
                }
            },
            // A dead connection, a 403 from a security plugin, or anything else
            // that never reaches the handler ends in the same sentence: the one
            // thing the owner needs is the route that does not depend on us.
            error: function() {
                settled(false, texts.failed, "Couldn't turn it on here. Turn it on in %s.");
            }
        });
    });

    // Step 4: Test Search
    $('#queryra-test-search').on('click', function() {
        var query = $('#queryra-test-query').val().trim();

        if (!query) {
            alert('Please enter a search query');
            return;
        }

        var $button = $(this);
        var originalText = $button.html();

        // Disable button
        $button.prop('disabled', true).html('<span class="dashicons dashicons-update" style="animation: rotation 2s infinite linear;"></span> Searching...');

        // Hide previous results/errors
        $('#queryra-test-results').hide();
        $('#queryra-no-results').hide();
        $('#queryra-search-error').hide();

        // Perform search
        $.ajax({
            url: queryraWizard.ajaxUrl,
            type: 'POST',
            data: {
                action: 'queryra_wizard_test_search',
                nonce: queryraWizard.nonce,
                query: query
            },
            success: function(response) {
                $button.prop('disabled', false).html(originalText);

                if (response.success) {
                    var results = response.data.results;
                    var total = response.data.total;

                    if (results.length === 0) {
                        $('#queryra-no-results').show();
                    } else {
                        // Build results HTML
                        var html = '<div style="border: 1px solid #dcdcde; border-radius: 4px; overflow: hidden;">';

                        results.forEach(function(item, index) {
                            var bgColor = index % 2 === 0 ? '#ffffff' : '#f9f9f9';
                            html += '<div style="display: flex; justify-content: space-between; padding: 12px 15px; border-bottom: 1px solid #f0f0f1; background: ' + bgColor + ';">';
                            html += '<span style="font-weight: 500; color: #1d2327;">' + escapeHtml(item.name) + '</span>';
                            html += '<span style="color: #2271b1; font-weight: 600;">' + escapeHtml(item.score) + '</span>';
                            html += '</div>';
                        });

                        html += '</div>';

                        $('#queryra-results-count').text('(' + total + ' found)');
                        $('#queryra-results-list').html(html);
                        $('#queryra-test-results').show();
                    }
                } else {
                    // is_html marks the server's own formatted message (FREE
                    // plan window notice with upgrade link). Everything else
                    // is plain text — possibly a raw API error — so escape it.
                    var errMsg = response.data.is_html
                        ? response.data.message
                        : escapeHtml(response.data.message);
                    $('#queryra-search-error').html('<div style="background: #fef2f2; border-left: 4px solid #dc3232; padding: 12px; border-radius: 4px; color: #dc3232;"><span class="dashicons dashicons-warning"></span> ' + errMsg + '</div>').show();
                }
            },
            error: function() {
                $button.prop('disabled', false).html(originalText);
                $('#queryra-search-error').html('<div style="background: #fef2f2; border-left: 4px solid #dc3232; padding: 12px; border-radius: 4px; color: #dc3232;"><span class="dashicons dashicons-warning"></span> Search failed. Please try again.</div>').show();
            }
        });
    });

    // Step 4: Enter key to search
    $('#queryra-test-query').on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            // .trigger('click'), not .click(): the shorthand is deprecated and
            // jQuery Migrate 3.6 (WordPress 7.2) logs a console warning for it.
            $('#queryra-test-search').trigger('click');
        }
    });

    // Helper: Show status message
    function showStatus(type, message) {
        var $status = $('#queryra-connection-status');
        var className = type === 'error' ? 'queryra-error' :
                        type === 'success' ? 'queryra-success' :
                        'queryra-info';

        $status.html('<div class="' + className + '">' + message + '</div>');

        if (type === 'success') {
            setTimeout(function() {
                $status.empty();
            }, 5000);
        }
    }

});
