#!/bin/sh
# SPDX-FileCopyrightText: 2026 Humdek, University of Bern
# SPDX-License-Identifier: MPL-2.0
#
# Stands in for `php` when docker/scheduler/prod-entrypoint.sh is run by hand to see how it stops (F95):
# a tick that works for a few seconds and a wait that lasts longer than the stop.
case "$*" in
  *execute-due*)
    echo "tick-start"
    sleep "${TICK_WORK:-6}"
    echo "tick-done"
    ;;
  *:wait*)
    sleep 40
    echo "timeout"
    ;;
esac
