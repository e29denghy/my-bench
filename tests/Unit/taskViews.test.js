import assert from "node:assert/strict";
import test from "node:test";
import { selectTasks } from "../../resources/js/taskViews.js";

const today = "2026-12-01";
const tasks = [
    { id: 1, title: "校对文案", status: "todo", scheduled: "2026-11-30" },
    { id: 2, title: "Review PDF", status: "doing", scheduled: null },
    { id: 3, title: "确认结果", status: "review", scheduled: today },
    { id: 4, title: "归档", status: "done", scheduled: null, completed_at: today + " 08:30:00" },
    { id: 5, title: "归档旧稿", status: "done", scheduled: "2026-12-02", completed_at: null },
    { id: 6, title: "打印 PDF", status: "todo", scheduled: "2026-12-02" },
    { id: 7, title: "安排会议", status: "todo", scheduled: today },
];

function ids(view, query) {
    return selectTasks(tasks, view, today, query).map((task) => task.id);
}

test("daily queues include overdue and ongoing work and use the actual completion date", () => {
    assert.deepEqual(ids("focus"), [1, 7, 2]);
    assert.deepEqual(ids("doing"), [2]);
    assert.deepEqual(ids("review"), [3]);
    assert.deepEqual(ids("todayDone"), [4]);
});

test("task list separates future and unscheduled open work and keeps older completed tasks", () => {
    assert.deepEqual(ids("upcoming"), [6]);
    assert.deepEqual(ids("unscheduled"), [2]);
    assert.deepEqual(ids("done"), [5, 4]);
    assert.equal(ids("all").length, tasks.length);
});

test("search combines with the selected view and ignores case and surrounding spaces", () => {
    assert.deepEqual(ids("all", " pdf "), [6, 2]);
    assert.deepEqual(ids("unscheduled", "PDF"), [2]);
    assert.deepEqual(ids("upcoming", "归档"), []);
});
