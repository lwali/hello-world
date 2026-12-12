// The member app sends photos of payment slips from a phone. A phone's photo is
// several megabytes; this makes a large one smaller in the browser before it is
// sent (longest side 1600 px, JPEG), which is plenty to read a slip and saves
// the member's data. Anything it cannot shrink is sent as it is.
window.ghalaShrink = async function (file, longest = 1600) {
    if (! /^image\/(jpeg|png|webp)$/.test(file.type) || file.size < 700 * 1024) {
        return file;
    }

    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, longest / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);

        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.82));

        if (! blob || blob.size >= file.size) {
            return file;
        }

        return new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
    } catch {
        return file;
    }
};
