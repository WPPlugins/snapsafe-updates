/* SnapSafe Updates admin JS — v1.0.0 */
(function ($) {
    'use strict';

    function showNotice(message, isError) {
        var $n = $('#snaps-notice');
        $n.removeClass('snaps-success snaps-error')
            .addClass(isError ? 'snaps-error' : 'snaps-success')
            .text(message)
            .show();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function post(action, data) {
        data = data || {};
        data.action = action;
        data.nonce = SNAPS_Admin.nonce;
        return $.post(SNAPS_Admin.ajaxUrl, data);
    }

    function setBusy($btn, busy) {
        $btn.prop('disabled', busy);
        if (busy) {
            $btn.data('orig-text', $btn.text()).text(SNAPS_Admin.i18n.working);
        } else if ($btn.data('orig-text')) {
            $btn.text($btn.data('orig-text'));
        }
    }

    // Safe Update (single item).
    $(document).on('click', '.snaps-safe-update', function (e) {
        e.preventDefault();
        var $btn = $(this);
        if (!window.confirm(SNAPS_Admin.i18n.confirmUpdate)) {
            return;
        }
        setBusy($btn, true);
        post('snaps_safe_update', {
            type: $btn.data('type'),
            slug: $btn.data('slug'),
            version_to: $btn.data('version-to') || ''
        })
            .done(function (resp) {
                if (resp && resp.success) {
                    showNotice(resp.data.message + ' ' + (resp.data.snapshot_id ? '(Snapshot #' + resp.data.snapshot_id + ')' : ''), false);
                    setTimeout(function () { window.location.reload(); }, 1500);
                } else {
                    showNotice((resp && resp.data && resp.data.message) ? resp.data.message : 'Update failed.', true);
                    setBusy($btn, false);
                }
            })
            .fail(function () {
                showNotice('Request failed. Check the SnapSafe Updates log.', true);
                setBusy($btn, false);
            });
    });

    // Safe Update All — runs items one at a time, in order.
    $(document).on('click', '#snaps-safe-update-all', function (e) {
        e.preventDefault();
        var $btn = $(this);
        var $items = $('.snaps-safe-update');
        if (!$items.length) {
            return;
        }
        if (!window.confirm(SNAPS_Admin.i18n.confirmUpdate + '\n\n' + $items.length + ' item(s) will be updated one at a time.')) {
            return;
        }
        setBusy($btn, true);
        var queue = $items.toArray();
        var failed = 0;

        function next() {
            if (!queue.length) {
                setBusy($btn, false);
                showNotice(failed ? failed + ' update(s) failed a health check or failed to update. Nothing was rolled back automatically — check the log and restore a snapshot manually if needed.' : 'All updates completed and health checks passed.', failed > 0);
                setTimeout(function () { window.location.reload(); }, 1500);
                return;
            }
            var $item = $(queue.shift());
            post('snaps_safe_update', {
                type: $item.data('type'),
                slug: $item.data('slug'),
                version_to: $item.data('version-to') || ''
            })
                .done(function (resp) {
                    if (!(resp && resp.success)) {
                        failed++;
                    }
                })
                .fail(function () { failed++; })
                .always(next);
        }
        next();
    });

    // Snapshot only.
    $(document).on('click', '.snaps-create-snapshot', function (e) {
        e.preventDefault();
        var $btn = $(this);
        setBusy($btn, true);
        post('snaps_create_snapshot', {
            type: $btn.data('type'),
            slug: $btn.data('slug')
        })
            .done(function (resp) {
                if (resp && resp.success) {
                    showNotice(resp.data.message, false);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    showNotice((resp && resp.data && resp.data.message) ? resp.data.message : 'Snapshot failed.', true);
                    setBusy($btn, false);
                }
            })
            .fail(function () {
                showNotice('Request failed.', true);
                setBusy($btn, false);
            });
    });

    // Rollback / Restore.
    $(document).on('click', '.snaps-rollback', function (e) {
        e.preventDefault();
        var $btn = $(this);
        if (!window.confirm(SNAPS_Admin.i18n.confirmRollback)) {
            return;
        }
        setBusy($btn, true);
        post('snaps_rollback', { snapshot_id: $btn.data('snapshot-id') })
            .done(function (resp) {
                if (resp && resp.success) {
                    showNotice(resp.data.message, false);
                    setTimeout(function () { window.location.reload(); }, 1500);
                } else {
                    showNotice((resp && resp.data && resp.data.message) ? resp.data.message : 'Restore failed.', true);
                    setBusy($btn, false);
                }
            })
            .fail(function () {
                showNotice('Request failed.', true);
                setBusy($btn, false);
            });
    });

    // Delete snapshot.
    $(document).on('click', '.snaps-delete-snapshot', function (e) {
        e.preventDefault();
        var $btn = $(this);
        if (!window.confirm(SNAPS_Admin.i18n.confirmDelete)) {
            return;
        }
        setBusy($btn, true);
        post('snaps_delete_snapshot', { snapshot_id: $btn.data('snapshot-id') })
            .done(function (resp) {
                if (resp && resp.success) {
                    showNotice(resp.data.message, false);
                    setTimeout(function () { window.location.reload(); }, 1000);
                } else {
                    showNotice((resp && resp.data && resp.data.message) ? resp.data.message : 'Delete failed.', true);
                    setBusy($btn, false);
                }
            })
            .fail(function () {
                showNotice('Request failed.', true);
                setBusy($btn, false);
            });
    });
})(jQuery);
