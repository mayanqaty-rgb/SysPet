#!/bin/bash

# SysPet - Mood Definitions

HAPPY="Happy"
TIRED="Tired"
HUNGRY="Hungry"
FEVERISH="Feverish"
SCARED="Scared"
WORRIED="Worried"
SLEEPING="Sleeping"

get_mood_description() {
    case "$1" in
        Happy)
            echo "Everything is below warning levels."
            ;;
        Tired)
            echo "CPU usage or system load is high."
            ;;
        Hungry)
            echo "Available disk space is low."
            ;;
        Feverish)
            echo "High CPU activity detected."
            ;;
        Scared)
            echo "A security event was detected."
            ;;
        Worried)
            echo "The system predicts possible trouble within 30 minutes."
            ;;
        Sleeping)
            echo "System activity has remained low for several minutes."
            ;;
        *)
            echo "Unknown mood."
            ;;
    esac
}
