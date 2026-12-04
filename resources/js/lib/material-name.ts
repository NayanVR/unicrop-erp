/**
 * A material is one product shared by the group, but each company may know it
 * by its own name. The server resolves the active company's name into
 * `display_name`; fall back to the material's default name.
 */
export type NamedMaterial = {
    name?: string | null;
    display_name?: string | null;
};

export const matName = (m?: NamedMaterial | null): string =>
    (m?.display_name || m?.name || '').toString();

/** A saved line that points at a material and remembers what it was called. */
export type MaterialLine = {
    raw_material_id?: number | null;
    material_name?: string | null;
    raw_material?: NamedMaterial | null;
};

/**
 * What to call the material on a saved line: what it is called now, or what
 * it was called when the line was written. `gone` is true once the material
 * has been deleted from inventory, so the screen can say so.
 */
export const lineMaterial = (line: MaterialLine): { label: string; gone: boolean } => {
    const live = matName(line.raw_material);

    if (live) return { label: live, gone: false };

    const remembered = (line.material_name ?? '').trim();

    if (remembered) return { label: remembered, gone: true };

    return { label: `Material #${line.raw_material_id ?? '?'}`, gone: true };
};
