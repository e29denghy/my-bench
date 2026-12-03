export const dispatchStates = { queued: "等待执行", running: "执行中", review: "待我验收", failed: "执行失败" };

export function pendingRun(run) {
    return run?.state === "queued" || run?.state === "running";
}
