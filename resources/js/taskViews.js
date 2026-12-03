export function matchesTaskView(task, view, today) {
    switch (view) {
        case "focus":
            return (
                task.status === "doing" ||
                (task.status === "todo" && !!task.scheduled && task.scheduled <= today)
            );
        case "todayDone":
            return task.status === "done" && task.completed_at?.slice(0, 10) === today;
        case "upcoming":
            return task.status !== "done" && task.scheduled > today;
        case "unscheduled":
            return task.status !== "done" && !task.scheduled;
        case "all":
            return true;
        default:
            return task.status === view;
    }
}

export function selectTasks(tasks, view, today, query = "") {
    const search = query.trim().toLowerCase();

    return tasks
        .filter((task) =>
            matchesTaskView(task, view, today) && task.title.toLowerCase().includes(search),
        )
        .sort((a, b) =>
            (a.scheduled || "9999").localeCompare(b.scheduled || "9999") || b.id - a.id,
        );
}
