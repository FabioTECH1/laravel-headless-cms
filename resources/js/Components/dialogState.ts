const openDialogs = new Set<symbol>();
let originalOverflow = '';
export function lockDialog(key: symbol) {
    if (!openDialogs.size) originalOverflow = document.body.style.overflow;
    openDialogs.add(key);
    document.body.style.overflow = 'hidden';
}
export function unlockDialog(key: symbol) {
    openDialogs.delete(key);
    if (!openDialogs.size) document.body.style.overflow = originalOverflow;
}
